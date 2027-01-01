<?php

namespace Tests\Unit;

use App\Routing\DrivingTimePlanner;
use App\Support\TripFrame;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\TestCase;

/** Der Zeitplan der Streckenplanung als Vorschlag für den Fahrtauftrag, ohne neue Anfrage beim Routendienst. */
class TripFrameTimesTest extends TestCase
{
    /** Betriebshof → Schule (15 Min. Einsteigen) → Zoo (4 Std.) → Schule → Betriebshof */
    private function trip(array $over = []): array
    {
        $leg = fn (int $minutes, bool $empty = false) => ['from' => 'a', 'to' => 'b', 'distance_m' => 1000, 'duration_s' => $minutes * 60, 'empty' => $empty];

        return $over + [
            'round_trip' => true, 'elapsed_s' => (30 + 15 + 90 + 240 + 90 + 30) * 60,
            'stops' => [['label' => 'Schule', 'dwell_minutes' => 15], ['label' => 'Zoo', 'dwell_minutes' => 240]],
            'legs' => [$leg(30, true), $leg(90), $leg(90), $leg(30, true)],
        ];
    }

    private function times(array $trip, string $start = '2027-05-10T06:00:00+02:00'): array
    {
        return array_map(fn (Carbon $c) => $c->copy()->timezone('Europe/Berlin')->format('H:i'), TripFrame::times($trip, $start, '2027-05-10', true, true));
    }

    public function test_alle_zeiten_kommen_aus_dem_zeitplan(): void
    {
        $this->assertEquals(['starts_at' => '06:00', 'staging_at' => '06:30', 'departure_at' => '06:45', 'arrival_at' => '08:15', 'return_at' => '12:15', 'return_arrival_at' => '13:45', 'ends_at' => '14:15'], $this->times($this->trip()));
    }

    public function test_angefangene_minuten_schieben_die_uhrzeit_nicht_auf_die_naechsten_fuenf(): void
    {
        // Der Kartendienst nennt Sekunden: 23 Sekunden mehr Fahrzeit dürfen aus 08:15 nicht 08:20 machen
        $trip = $this->trip();
        $trip['legs'][1]['duration_s'] += 23;
        $trip['elapsed_s'] += 23;
        $this->assertSame('08:15', $this->times($trip)['arrival_at']);
        $this->assertSame('12:15', $this->times($trip)['return_at']);
        $trip['legs'][1]['duration_s'] += 60;
        $trip['elapsed_s'] += 60;
        $this->assertSame('08:20', $this->times($trip)['arrival_at']);
    }

    public function test_ohne_aufenthalt_am_ziel_bleibt_die_rueckfahrt_offen(): void
    {
        $trip = $this->trip();
        $trip['stops'][1]['dwell_minutes'] = 0;
        $trip['elapsed_s'] -= 240 * 60;
        $this->assertArrayNotHasKey('return_at', $this->times($trip));
        $this->assertSame('08:15', $this->times($trip)['arrival_at']);
    }

    public function test_passt_die_gesamtdauer_nicht_gibt_es_keinen_geratenen_vorschlag(): void
    {
        $this->assertSame(['starts_at', 'ends_at'], array_keys($this->times($this->trip(['elapsed_s' => 99999]))));
    }

    public function test_pausen_zaehlen_mit(): void
    {
        $trip = $this->trip();
        $trip['legs'][1]['duration_s'] = $trip['legs'][2]['duration_s'] = 5 * 3600;
        $trip['stops'][1]['driver_free'] = true;
        // Hin 5 Std. mit 45 Min. Pause: Ankunft 12:30, ab 16:30; zurück 5 Std. mit Pause 22:15, Betriebshof 22:45. Das sprengt den
        // Arbeitstag, die Planung legt deshalb eine Ruhezeit ein. Bis zur Abfahrt am Ziel ändert das nichts.
        $plan = (new DrivingTimePlanner)->plan([
            ['drive_s' => 1800, 'dwell_s' => 900], ['drive_s' => 18000, 'dwell_s' => 14400, 'driver_free' => true], ['drive_s' => 18000], ['drive_s' => 1800],
        ]);
        $trip['elapsed_s'] = $plan['summary']['elapsed_s'];
        $this->assertSame('16:30', $this->times($trip)['return_at']);
    }
}
