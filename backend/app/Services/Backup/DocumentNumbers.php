<?php

namespace App\Services\Backup;

use App\Enums\DocumentType;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Belegnummern und festgeschriebene Belege beim Zurückspielen (GoBD).
 *
 * Eine einmal vergebene Nummer steht auf einem Beleg, den der Kunde vielleicht schon hat. Deshalb zählen die Nummernkreise nach
 * dem Zurückspielen dort weiter, wo sie vorher standen, auch wenn der Beleg selbst nicht mehr im Programm ist. Welche Belege
 * das betrifft, steht danach im Änderungsprotokoll.
 */
class DocumentNumbers
{
    private const JOURNAL_KEY = 'belegnummern';

    public function __construct(private BackupJournal $journal) {}

    /**
     * Festgeschriebene Belege, die ein Stand von diesem Zeitpunkt noch nicht enthält.
     *
     * @return list<array{id: string, number: string, label: string, finalized_at: string}>
     */
    public function finalizedSince(Carbon $since): array
    {
        if (! Schema::hasTable('documents')) {
            return [];
        }

        return DB::table('documents')->whereNotNull('finalized_at')->where('finalized_at', '>=', $since->copy()->utc())
            ->orderBy('finalized_at')->orderBy('number')->get(['id', 'number', 'type', 'finalized_at'])
            ->map(fn ($d) => [
                'id' => $d->id,
                'number' => (string) $d->number,
                'label' => DocumentType::tryFrom($d->type)?->label() ?? $d->type,
                'finalized_at' => Carbon::parse($d->finalized_at, 'UTC')->toIso8601String(),
            ])->all();
    }

    /** Vor dem Zurückspielen. Steht im Sicherungsordner, damit es einen abgebrochenen Versuch übersteht. */
    public function remember(?string $stateFrom): void
    {
        $before = $this->journal->get(self::JOURNAL_KEY) ?? ['ranges' => [], 'documents' => []];

        $ranges = collect($before['ranges'])->keyBy('type')->all();
        if (Schema::hasTable('number_ranges')) {
            foreach (DB::table('number_ranges')->get() as $row) {
                $row = (array) $row;
                $ranges[$row['type']] = isset($ranges[$row['type']]) ? [...$row, ...$this->higher($row, $ranges[$row['type']])] : $row;
            }
        }

        $documents = collect($before['documents'])->keyBy('id');
        // Ein Tag Spielraum: Welche Belege wirklich fehlen, zeigt erst der Vergleich nach dem Zurückspielen.
        foreach ($this->finalizedSince($stateFrom ? Carbon::parse($stateFrom)->subDay() : Carbon::createFromTimestamp(0)) as $d) {
            $documents[$d['id']] = $d;
        }

        $this->journal->set(self::JOURNAL_KEY, ['ranges' => array_values($ranges), 'documents' => $documents->values()->all()]);
    }

    /** Nach dem Zurückspielen: Nummernkreise nie unter den früheren Stand fallen lassen. */
    public function carryForward(): void
    {
        foreach ($this->remembered()['ranges'] as $old) {
            $now = DB::table('number_ranges')->where('type', $old['type'])->first();
            if ($now === null) {
                $columns = array_flip(Schema::getColumnListing('number_ranges'));
                DB::table('number_ranges')->insert(array_intersect_key($old, $columns));

                continue;
            }
            DB::table('number_ranges')->where('type', $old['type'])->update($this->higher((array) $now, $old));
        }
    }

    /** @return list<array{number: string, label: string, finalized_at: string}> Belege, die vorher festgeschrieben waren und jetzt fehlen */
    public function lost(): array
    {
        $documents = $this->remembered()['documents'];
        $kept = collect(array_chunk(array_column($documents, 'id'), 1000))
            ->flatMap(fn (array $ids) => DB::table('documents')->whereIn('id', $ids)->whereNotNull('finalized_at')->pluck('id'))->flip();

        return array_values(array_map(
            fn (array $d) => ['number' => $d['number'], 'label' => $d['label'], 'finalized_at' => $d['finalized_at']],
            array_filter($documents, fn (array $d) => ! $kept->has($d['id'])),
        ));
    }

    public function forget(): void
    {
        $this->journal->set(self::JOURNAL_KEY, null);
    }

    private function remembered(): array
    {
        return $this->journal->get(self::JOURNAL_KEY) ?? ['ranges' => [], 'documents' => []];
    }

    /** @return array{next_number: int, last_year: ?int} der weiter fortgeschrittene von zwei Ständen */
    private function higher(array $a, array $b): array
    {
        $yearA = (int) $a['last_year'];
        $yearB = (int) $b['last_year'];
        // Beginnt die Zählung jedes Jahr neu, gilt der Stand des späteren Jahres.
        if ($a['reset_yearly'] && $b['reset_yearly'] && $yearA !== $yearB) {
            $later = $yearA > $yearB ? $a : $b;

            return ['next_number' => (int) $later['next_number'], 'last_year' => (int) $later['last_year']];
        }

        return ['next_number' => max((int) $a['next_number'], (int) $b['next_number']), 'last_year' => max($yearA, $yearB) ?: null];
    }
}
