<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Enums\TripOrderStatus;
use App\Models\TripOrder;
use App\Models\User;
use App\Services\TripOrderPdf;
use App\Services\TripReportService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Concerns\MakesTripOrders;
use Tests\TestCase;

/** Hinfahrt, Fahrt vor Ort und Rückfahrt in einem Auftrag: Der Bus steht zwischen den Strecken am Ziel, nicht am Betriebshof. */
class TripFrameTest extends TestCase
{
    use MakesTripOrders, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(SettingsSeeder::class);
        $this->actingAs(User::factory()->create(['role' => Role::Disponent]), 'sanctum');
    }

    /** Reise Dresden vom 10. bis 14.05.2027, Ausflug am 12. */
    private function order(array $over = [], array $trip = []): TripOrder
    {
        $route = ['trip' => $trip + ['loaded_km' => 68, 'empty_km' => 0, 'drive_s' => 5580, 'days' => 1,
            'stops' => [['label' => 'Messering 6, Dresden'], ['label' => 'Am Schloßpark 19, Königsbrück']], 'legs' => []]];
        $leg = fn (string $title, string $day, bool $from, bool $to) => ['title' => $title, 'date_from' => $day, 'date_to' => $day, 'from_depot' => $from, 'to_depot' => $to,
            'starts_at' => "$day 07:00:00", 'ends_at' => "$day 15:00:00", 'route' => $route];

        return $this->makeTripOrder($over + ['title' => 'Dresden', 'external_company' => 'Bus Huber', 'status' => TripOrderStatus::Disponiert], [
            $leg('Hin', '2027-05-10', true, false), $leg('Ausflug', '2027-05-12', false, false), $leg('Zurück', '2027-05-14', false, true),
        ]);
    }

    public function test_jede_strecke_fragt_nach_den_passenden_zeiten(): void
    {
        $order = $this->order();
        $url = "/api/trip-orders/{$order->id}";
        $labels = array_column($this->getJson($url)->assertOk()->json('legs'), 'labels');
        $this->assertSame([['Abfahrt Betriebshof', 'Ankunft am Ziel'], ['Abfahrt', 'Ende der Fahrt'], ['Abfahrt am Ziel', 'Rückkehr Betriebshof']], array_map(fn ($l) => [$l['start'], $l['end']], $labels));
        $this->assertSame('Messering 6, Dresden', $labels[1]['start_place']);

        // Vor Ort steigen die Gäste vor der Abfahrt ein
        $this->putJson($url, $this->leg($order, ['staging_at' => '2027-05-12T07:30:00Z'], 1))->assertUnprocessable();
        $this->putJson($url, $this->leg($order, ['staging_at' => '2027-05-12T06:30:00Z'], 1))->assertOk();
        $this->putJson($url, $this->leg($order, ['ends_at' => '2027-05-12T06:00:00Z'], 1))->assertUnprocessable();
        // Eine Strecke beginnt nie, bevor die vorige zu Ende ist
        $text = $this->putJson($url, $this->leg($order, ['starts_at' => '2027-05-10T14:00:00Z', 'staging_at' => null], 1))->assertUnprocessable()->json('errors.assignment.0');
        $this->assertStringContainsString('„Ausflug“ beginnt, bevor „Hin“ zu Ende ist', $text);
        $this->assertSame('2027-05-12', $order->legs()->get()[1]->date_from->toDateString());
    }

    public function test_fahrerblatt_und_rueckerfassung_nennen_den_betriebshof_nur_am_anfang_und_am_ende(): void
    {
        $order = $this->order(['date_from' => null]);
        $legs = array_map(fn ($leg) => app(TripReportService::class)->report($order)['legs'][$leg], [0, 1, 2]);

        $this->assertSame([
            ['Abfahrt Betriebshof', 'Abfahrt erster Halt', 'Ankunft Ziel'],
            ['Abfahrt erster Halt', 'Ende der Fahrt'],
            ['Abfahrt erster Halt', 'Ankunft Ziel', 'Ende am Betriebshof'],
        ], array_map(fn ($l) => array_column($l['times'], 'event'), $legs));
        // Alle Kilometer des Ausflugs sind mit Gästen
        $this->assertSame([null, 'befoerderung'], array_column($legs[1]['times'], 'leg'));
        $this->assertEquals(['Abfahrt erster Halt' => '12.05.2027 09:00', 'Ende der Fahrt' => '12.05.2027 17:00'], (array) $legs[1]['planned_times']);

        // Ein Blatt für die ganze Reise, jede Strecke steht darauf
        $html = app(TripOrderPdf::class)->html($order);
        foreach (['Hin', 'Ausflug', 'Zurück', 'Rückkehr Betriebshof'] as $text) {
            $this->assertStringContainsString($text, $html);
        }
    }

    public function test_ausflug_mit_rueckweg_endet_wieder_am_ersten_halt(): void
    {
        $order = $this->order([], ['round_trip' => true]);

        $this->assertSame('Messering 6, Dresden', $this->getJson("/api/trip-orders/{$order->id}")->json('legs.1.labels.end_place'));
        $times = app(TripReportService::class)->report($order)['legs'][1]['times'];
        $this->assertSame(['Abfahrt erster Halt', 'Ankunft Ziel', 'Abfahrt Rückreise', 'Ende der Fahrt'], array_column($times, 'event'));
        $this->assertSame(['Messering 6, Dresden', 'Am Schloßpark 19, Königsbrück', 'Am Schloßpark 19, Königsbrück', 'Messering 6, Dresden'], array_column($times, 'place'));
    }

    public function test_bezeichnung_laesst_sich_ueberschreiben(): void
    {
        $order = $this->order();
        $url = "/api/trip-orders/{$order->id}";
        $this->putJson($url, ['title' => 'Klassenfahrt 8b'])->assertOk()->assertJsonPath('title', 'Klassenfahrt 8b');
        $this->putJson($url, ['title' => ' '])->assertUnprocessable()->assertJsonValidationErrors(['title']);

        // Auch wenn der Fahrer den Auftrag schon hat
        $order->fresh()->forceFill(['status' => TripOrderStatus::Ausgegeben, 'number' => 'FA-2027-00001'])->save();
        $this->putJson($url, ['title' => 'Ausflug'])->assertOk();
        $this->assertNotNull($order->fresh()->changed_at);

        // Regelmäßige Fahrten hängen über die Bezeichnung zusammen
        $order->fresh()->forceFill(['unit_price' => 180])->save();
        $this->putJson($url, ['title' => 'Anders'])->assertUnprocessable();
    }
}
