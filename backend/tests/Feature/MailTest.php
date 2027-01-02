<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\CompanySetting;
use App\Models\Customer;
use App\Models\Document;
use App\Models\Driver;
use App\Models\MailSetting;
use App\Models\SentMail;
use App\Models\TripOrder;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\Mail\MailException;
use App\Services\Mail\MailTransport;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Mime\Email;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** E-Mail-Versand: Belege und Fahrtaufträge über das Postfach der Firma (docs/PLAN-EMAIL.md). */
class MailTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    private const SECRET = 'ganz-geheimes-Passwort';

    private Customer $customer;

    /** Statt des Mailservers: merkt sich, was hinausginge */
    private object $server;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->seed(SettingsSeeder::class);
        CompanySetting::current()->update([
            'name' => 'Busreisen Muster GmbH', 'managing_director' => 'Max Muster', 'street' => 'Hafenstr. 5', 'postal_code' => '20457', 'city' => 'Hamburg',
            'tax_number' => '12/345/67890', 'vat_id' => 'DE123456789', 'payment_term_days' => 14, 'email' => 'info@muster.de', 'phone' => '040 1', 'iban' => 'DE02120300000000202051',
        ]);
        $this->customer = Customer::factory()->create([
            'type' => 'firma', 'company_name' => 'Reisebüro Sonnenschein', 'first_name' => null, 'last_name' => null, 'email' => 'info@sonnenschein.de', 'street' => 'Hauptstr. 1', 'postal_code' => '80331', 'city' => 'München',
        ]);
        config(['mail.live' => true, 'mail.test_to' => null]);
        MailSetting::create(['from_address' => 'info@muster.de', 'from_name' => 'Busreisen Muster', 'host' => 'smtp.muster.de', 'port' => 465, 'username' => 'info@muster.de', 'password' => self::SECRET, 'copy_to' => 'archiv@muster.de']);

        $this->server = new class extends MailTransport
        {
            /** @var list<Email> */
            public array $mails = [];

            public ?MailException $error = null;

            public function send(MailSetting $box, Email $mail): void
            {
                if ($this->error) {
                    throw $this->error;
                }
                $this->mails[] = $mail;
            }
        };
        $this->app->instance(MailTransport::class, $this->server);
    }

    private function as(Role $role): static
    {
        return $this->actingAs(User::factory()->create(['role' => $role]), 'sanctum');
    }

    private function issued(string $type = 'rechnung'): Document
    {
        $id = $this->as(Role::Buchhaltung)->postJson('/api/documents', [
            'type' => $type, 'customer_id' => $this->customer->id, 'pickup_place' => 'Schulhof', 'destination' => 'Ulm', 'service_date_from' => '2027-05-10', 'service_date_to' => '2027-05-10',
            'subject' => 'Busfahrt', 'lines' => [['title' => 'Fahrt', 'quantity' => 1, 'unit' => 'Fahrt', 'unit_price' => '1000', 'tax_rate' => 19]],
        ])->assertCreated()->json('id');
        $this->postJson("/api/documents/$id/finalize")->assertOk();

        return Document::findOrFail($id);
    }

    private function send(string $url, array $over = [])
    {
        return $this->postJson("/api/$url/mail", $over + ['request_id' => (string) Str::uuid(), 'to' => 'info@sonnenschein.de', 'subject' => 'Betreff', 'body' => 'Guten Tag']);
    }

    /** @return list<array{0: string, 1: string}> Name und Inhalt der Anhänge */
    private function files(Email $mail): array
    {
        return array_map(fn ($a) => [$a->getFilename(), $a->getBody()], $mail->getAttachments());
    }

    public function test_rechnung_geht_mit_dem_archiv_pdf_hinaus_und_gilt_danach_als_verschickt(): void
    {
        $doc = $this->issued();
        $draft = $this->getJson("/api/documents/$doc->id/mail")->assertOk()->json();
        $this->assertSame(['ready', 'live', 'info@sonnenschein.de', 'archiv@muster.de', null], [$draft['status'], $draft['mode'], $draft['to'], $draft['copy_to'], $draft['last']]);
        $this->assertSame("Rechnung $doc->number", $draft['subject']);
        $this->assertStringContainsString('bis zum '.$doc->due_date->format('d.m.Y'), $draft['body']);
        $this->assertStringContainsString('Busreisen Muster GmbH', $draft['body']);
        $this->assertStringNotContainsString('{', $draft['body']);

        $this->send("documents/$doc->id", ['to' => 'info@sonnenschein.de; chef@sonnenschein.de'])->assertOk()->assertJsonPath('mails.0.state', 'gesendet');

        $this->assertCount(1, $this->server->mails);
        $mail = $this->server->mails[0];
        $this->assertSame([["Rechnung-$doc->number.pdf", Storage::disk('local')->get($doc->archive_path)]], $this->files($mail));
        $this->assertSame(['info@sonnenschein.de', 'chef@sonnenschein.de'], array_map(fn ($a) => $a->getAddress(), $mail->getTo()));
        // Die Kopie ist blind: Im Kopf, den der Kunde sieht, steht sie nicht
        $this->assertSame('archiv@muster.de', $mail->getBcc()[0]->getAddress());
        $this->assertStringNotContainsString('archiv@muster.de', $mail->getPreparedHeaders()->toString());

        $shown = $this->getJson("/api/documents/$doc->id")->assertOk()->json();
        $this->assertNotNull($shown['sent_at']);
        $this->assertSame(['info@sonnenschein.de', 'chef@sonnenschein.de'], $shown['mails'][0]['to']);
        $this->assertSame(1, AuditLog::where('event', 'mail_sent')->count());
    }

    public function test_doppelklick_sendet_nur_einmal_und_ein_spaeterer_versand_behaelt_das_erste_datum(): void
    {
        $doc = $this->issued();
        $id = (string) Str::uuid();
        $this->send("documents/$doc->id", ['request_id' => $id])->assertOk();
        $this->send("documents/$doc->id", ['request_id' => $id])->assertOk();
        $this->assertCount(1, $this->server->mails);

        $first = $doc->fresh()->sent_at;
        $this->travel(2)->days();
        $this->send("documents/$doc->id")->assertOk();
        $this->assertCount(2, $this->server->mails);
        $this->assertTrue($first->equalTo($doc->fresh()->sent_at));
    }

    public function test_lehnt_der_mailserver_ab_gilt_nichts_als_verschickt(): void
    {
        $doc = $this->issued('angebot');
        $this->server->error = new MailException('Das Postfach lehnt die Anmeldung ab.');
        $this->send("documents/$doc->id")->assertStatus(424)->assertJson(['message' => 'Das Postfach lehnt die Anmeldung ab.', 'unclear' => false]);
        $this->assertNull($doc->fresh()->sent_at);
        $this->assertSame(0, $doc->contactNotes()->count());
        $this->assertSame('fehler', SentMail::sole()->status);

        $this->server->error = new MailException('Unklar.', unclear: true);
        $this->send("documents/$doc->id")->assertStatus(424)->assertJsonPath('unclear', true);
        $this->assertNull($doc->fresh()->sent_at);
        $this->assertSame(1, SentMail::where('status', 'unklar')->count());
    }

    public function test_beschaedigtes_archiv_geht_nicht_hinaus(): void
    {
        $doc = $this->issued();
        Storage::disk('local')->put($doc->archive_path, 'kaputt');
        $this->send("documents/$doc->id")->assertStatus(424);
        $this->assertSame([], $this->server->mails);
        $this->assertNull($doc->fresh()->sent_at);
    }

    public function test_e_rechnung_als_zugferd_und_fuer_behoerden_als_pdf_und_xml(): void
    {
        $shown = fn (Document $d) => [$this->getJson("/api/documents/$d->id")->json('mail_format.label'), $this->getJson("/api/documents/$d->id/mail")->json('format.label')];
        $this->assertSame(['PDF', 'PDF'], $shown($this->issued()));

        $this->customer->update(['einvoice' => true, 'buyer_reference' => 'Bestellung 7']);
        $doc = $this->issued();
        $this->assertSame(['ZUGFeRD', 'ZUGFeRD'], $shown($doc));
        $this->send("documents/$doc->id")->assertOk();
        $files = $this->files($this->server->mails[0]);
        $this->assertSame(["Rechnung-$doc->number.pdf"], array_column($files, 0));
        $this->assertNotSame(Storage::disk('local')->get($doc->archive_path), $files[0][1]);
        $this->assertSame('ZUGFeRD', $this->getJson("/api/documents/$doc->id")->json('mails.0.format'));

        $this->customer->update(['buyer_reference' => '04011000-1234512345-06']);
        $doc = $this->issued();
        $this->assertSame(['PDF und XML', 'PDF und XML'], $shown($doc));
        $this->send("documents/$doc->id")->assertOk();
        $files = $this->files($this->server->mails[1]);
        $this->assertSame(["Rechnung-$doc->number.pdf", "Rechnung-$doc->number.xml"], array_column($files, 0));
        $this->assertSame(Storage::disk('local')->get($doc->einvoice_path), $files[1][1]);
    }

    public function test_angebot_traegt_den_kontakt_ein_aber_nie_ueber_die_antwort_des_kunden_hinweg(): void
    {
        $doc = $this->issued('angebot');
        $this->send("documents/$doc->id")->assertOk();
        $note = $doc->contactNotes()->sole();
        $this->assertSame(['email', 'offen', now('Europe/Berlin')->addDays(7)->toDateString()], [$note->channel, $note->result, $note->follow_up_on->toDateString()]);

        $this->postJson("/api/documents/$doc->id/contacts", ['contacted_on' => now()->toDateString(), 'channel' => 'telefon', 'result' => 'zugesagt'])->assertCreated();
        $this->send("documents/$doc->id")->assertOk();
        $this->assertSame(2, $doc->contactNotes()->count());
    }

    public function test_empfaenger_rechnungsadresse_zuerst_und_fehlende_adresse_laesst_sich_speichern(): void
    {
        $this->customer->update(['invoice_email' => 'rechnung@sonnenschein.de']);
        $this->customer->contacts()->create(['salutation' => 'Frau', 'first_name' => 'Eva', 'last_name' => 'Huber', 'email' => 'huber@sonnenschein.de', 'is_primary' => true]);
        $offer = $this->issued('angebot');
        $invoice = $this->issued();
        $this->assertSame('info@sonnenschein.de', $this->getJson("/api/documents/$offer->id/mail")->json('to'));
        $draft = $this->getJson("/api/documents/$invoice->id/mail")->json();
        $this->assertSame('rechnung@sonnenschein.de', $draft['to']);
        $this->assertSame('Guten Tag Frau Huber,', collect($draft['recipients'])->firstWhere('email', 'huber@sonnenschein.de')['greeting']);
        $this->assertNull($draft['save_to']);

        $this->customer->contacts()->delete();
        $this->customer->update(['invoice_email' => null, 'email' => null]);
        $draft = $this->getJson("/api/documents/$invoice->id/mail")->json();
        $this->assertSame(['', 'Beim Kunden speichern'], [$draft['to'], $draft['save_to']]);
        $this->send("documents/$invoice->id", ['to' => 'neu@sonnenschein.de', 'save_address' => true])->assertOk();
        $this->assertSame('neu@sonnenschein.de', $this->customer->fresh()->email);
    }

    public function test_was_sich_nicht_verschicken_laesst(): void
    {
        $doc = $this->issued();
        $this->send("documents/$doc->id", ['to' => 'kein-at'])->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->send("documents/$doc->id", ['to' => ' , '])->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->send("documents/$doc->id", ['subject' => "A\r\nBcc: x@y.de"])->assertUnprocessable();
        $this->send("documents/$doc->id", ['to' => 'schule@kunde.example'])->assertStatus(424);

        $this->postJson("/api/documents/$doc->id/cancel")->assertSuccessful();
        $this->send("documents/$doc->id")->assertUnprocessable();
        $draft = $this->postJson('/api/documents', ['type' => 'rechnung', 'customer_id' => $this->customer->id, 'service_date_from' => '2027-05-10', 'lines' => [['title' => 'F', 'quantity' => 1, 'unit' => 'x', 'unit_price' => '1', 'tax_rate' => 19]]])->assertCreated()->json('id');
        $this->send("documents/$draft")->assertUnprocessable();

        $this->as(Role::Fahrer);
        $this->send("documents/$doc->id")->assertForbidden();
        $this->assertSame([], $this->server->mails);
    }

    public function test_ohne_mail_live_geht_nichts_an_den_kunden(): void
    {
        $doc = $this->issued();
        config(['mail.live' => false]);
        $this->getJson("/api/documents/$doc->id/mail")->assertJsonPath('mode', 'log');
        $this->send("documents/$doc->id", ['to' => 'schule@kunde.example'])->assertOk()->assertJsonPath('mails.0.mode', 'log');
        $this->assertSame([], $this->server->mails);

        config(['mail.test_to' => 'test@betreiber.de']);
        $this->send("documents/$doc->id")->assertOk();
        $mail = $this->server->mails[0];
        $this->assertSame('test@betreiber.de', $mail->getTo()[0]->getAddress());
        $this->assertSame([], $mail->getBcc());

        // Produktivserver ohne Schalter: nicht vortäuschen, sonst gälte die Rechnung als verschickt
        config(['mail.test_to' => null]);
        $other = $this->issued();
        $this->app['env'] = 'production';
        $this->getJson("/api/documents/$other->id/mail")->assertJsonPath('status', 'off');
        $this->send("documents/$other->id")->assertStatus(424);
        $this->app['env'] = 'testing';
        $this->assertNull($other->fresh()->sent_at);
    }

    public function test_fahrtauftrag_an_den_fahrer_erledigt_fahrer_informieren(): void
    {
        $driver = Driver::factory()->create(['first_name' => 'Anna', 'last_name' => 'Huber', 'email' => null]);
        $order = $this->makeTripOrder(['status' => 'ausgegeben', 'number' => 'FA-1', 'changed_at' => now(), 'driver_id' => $driver->id, 'vehicle_id' => Vehicle::factory()->create()->id,
            'customer_id' => $this->customer->id, 'date_from' => '2027-05-10', 'date_to' => '2027-05-10', 'starts_at' => '2027-05-10 04:00:00', 'ends_at' => '2027-05-10 16:00:00']);
        $this->as(Role::Disponent);
        $draft = $this->getJson("/api/trip-orders/$order->id/mail")->assertOk()->json();
        $this->assertSame(['', 'Beim Fahrer speichern'], [$draft['to'], $draft['save_to']]);
        $this->assertStringContainsString('Guten Tag Anna Huber,', $draft['body']);
        $this->assertStringContainsString('10.05.2027, 06:00 Uhr', $draft['body']);

        // Der Blick auf den Anhang informiert niemanden
        $this->get("/api/trip-orders/$order->id/pdf?ansehen=1")->assertOk();
        $this->assertNotNull($order->fresh()->changed_at);

        $this->send("trip-orders/$order->id", ['to' => 'anna@fahrer.de', 'save_address' => true])->assertOk();
        $this->assertNull($order->fresh()->changed_at);
        $this->assertSame('anna@fahrer.de', $driver->fresh()->email);
        $this->assertStringStartsWith('%PDF-', $this->files($this->server->mails[0])[0][1]);
        $this->getJson("/api/trip-orders/$order->id")->assertJsonPath('mails.0.to', ['anna@fahrer.de']);

        $this->as(Role::Buchhaltung);
        $this->send("trip-orders/$order->id")->assertForbidden();
    }

    public function test_fremdunternehmer_letzte_adresse_wird_vorgeschlagen_und_nicht_ausgegebenes_bleibt_da(): void
    {
        $make = fn (string $number, string $status = 'ausgegeben'): TripOrder => $this->makeTripOrder(['status' => $status, 'number' => $number, 'external_company' => 'Omnibus Meier', 'date_from' => '2027-05-10', 'date_to' => '2027-05-10']);
        $this->as(Role::Admin);
        $first = $make('FA-1');
        $this->getJson("/api/trip-orders/$first->id/mail")->assertJsonPath('to', '')->assertJsonPath('save_to', null);
        $this->send("trip-orders/$first->id", ['to' => 'dispo@meier.de'])->assertOk();
        $second = $make('FA-2');
        $this->getJson("/api/trip-orders/$second->id/mail")->assertJsonPath('to', 'dispo@meier.de');

        $open = $make('FA-3', 'disponiert');
        $this->send("trip-orders/$open->id")->assertUnprocessable();
    }

    // ---------- Einstellungen ----------

    private function input(array $over = []): array
    {
        $state = $this->getJson('/api/settings/mail')->assertOk()->json();

        return $over + array_intersect_key($state, array_flip(['from_address', 'from_name', 'host', 'port', 'username', 'copy_to', 'signature', 'templates']));
    }

    public function test_passwort_steht_nirgends_und_geht_nie_an_einen_anderen_server(): void
    {
        $this->as(Role::Admin);
        $this->assertStringNotContainsString(self::SECRET, $this->getJson('/api/settings/mail')->assertOk()->getContent());
        $this->assertStringNotContainsString(self::SECRET, (string) DB::table('mail_settings')->value('password'));

        $this->putJson('/api/settings/mail', $this->input(['host' => 'smtp.anders.de']))->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->putJson('/api/settings/mail', $this->input(['from_name' => 'Neu']))->assertOk();
        $this->assertSame(self::SECRET, MailSetting::sole()->password);
        $this->putJson('/api/settings/mail', $this->input(['host' => 'smtp.anders.de', 'password' => 'noch-geheimer']))->assertOk();
        $this->assertSame('noch-geheimer', MailSetting::sole()->password);
        $log = json_encode(AuditLog::all());
        $this->assertStringNotContainsString('geheim', $log);
        $this->assertStringContainsString('smtp.anders.de', $log);

        $this->as(Role::Disponent)->getJson('/api/settings/mail')->assertForbidden();
    }

    public function test_texte_eigene_vorgabe_und_falsche_platzhalter(): void
    {
        $this->as(Role::Admin);
        $input = $this->input();
        $input['templates']['rechnung'] = ['subject' => 'Ihre Rechnung {nummer}', 'body' => "{anrede}\nhier ist sie. {firma}"];
        $this->putJson('/api/settings/mail', $input)->assertOk();
        $this->assertSame(1, DB::table('mail_templates')->count());
        $doc = $this->issued();
        $this->assertSame("Ihre Rechnung $doc->number", $this->getJson("/api/documents/$doc->id/mail")->json('subject'));

        $this->as(Role::Admin);
        $input['templates']['angebot']['body'] = 'Fällig {faellig}';
        $this->putJson('/api/settings/mail', $input)->assertUnprocessable()->assertJsonValidationErrors('templates.angebot.body');
    }

    public function test_testmail_geht_immer_an_die_eingetippte_adresse(): void
    {
        $this->as(Role::Admin);
        foreach ([[true, null], [true, 'probe@muster.de'], [false, 'probe@muster.de'], [false, null]] as $i => [$live, $testTo]) {
            config(['mail.live' => $live, 'mail.test_to' => $testTo]);
            $this->getJson('/api/settings/mail')->assertJsonPath('test_to', $testTo);
            $this->postJson('/api/settings/mail/test', ['to' => 'ich@privat.de'])->assertOk()->assertJsonPath('ok', true);
            $mail = $this->server->mails[$i];
            $this->assertSame(['ich@privat.de', 'archiv@muster.de'], [$mail->getTo()[0]->getAddress(), $mail->getBcc()[0]->getAddress()]);
        }

        // Ist es das Archivpostfach selbst, kommt sie dort nicht doppelt an
        $this->postJson('/api/settings/mail/test', ['to' => 'archiv@muster.de'])->assertOk()->assertJsonPath('ok', true);
        $this->assertSame([], $this->server->mails[4]->getBcc());
        $this->postJson('/api/settings/mail/test', ['to' => 'kaputt'])->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->postJson('/api/settings/mail/test')->assertUnprocessable()->assertJsonValidationErrors('to');
        $this->assertCount(5, $this->server->mails);
    }

    public function test_ohne_postfach_sagt_das_fenster_was_fehlt(): void
    {
        MailSetting::query()->delete();
        $doc = $this->issued();
        $this->getJson("/api/documents/$doc->id/mail")->assertJson(['status' => 'setup', 'can_setup' => false]);
        $this->send("documents/$doc->id")->assertStatus(424);
    }

    public function test_interne_server_sind_gesperrt(): void
    {
        foreach (['127.0.0.1', '10.0.0.5', '192.168.1.1', 'localhost'] as $host) {
            try {
                (new MailTransport)->send(new MailSetting(['host' => $host, 'port' => 465, 'username' => 'x', 'password' => 'y']), new Email);
                $this->fail($host);
            } catch (MailException $e) {
                $this->assertStringContainsString('nicht erlaubt', $e->getMessage());
            }
        }
    }

    public function test_haekchen_gibt_es_fuer_jeden_festgeschriebenen_beleg(): void
    {
        $doc = $this->issued('angebot');
        $this->putJson("/api/documents/$doc->id/sent", ['sent' => true])->assertOk();
        $this->assertNotNull($doc->fresh()->sent_at);
    }
}
