<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Suchwörter einer Reise (Tabelle `journey_search_terms`): jedes Wort aus Reisetitel, Streckentiteln und allen Orten der Strecken.
 * Die Suche trifft damit jedes Wort am Anfang (`term LIKE 'text%'`, Index), auch einen Zwischenhalt, der nicht im Titel steht.
 * Die Wörter werden beim Speichern von Reise und Strecke neu geschrieben (siehe Journey und JourneySection).
 */
final class JourneySearchTerms
{
    /** @return list<string> Wörter ab zwei Zeichen, ohne Satzzeichen */
    public static function words(string $text): array
    {
        $parts = preg_split('/[^\p{L}\p{N}]+/u', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];

        return array_values(array_filter($parts, fn (string $w) => mb_strlen($w) >= 2));
    }

    public static function refresh(string $journeyId): void
    {
        $title = DB::table('journeys')->where('id', $journeyId)->value('title');
        if ($title === null) {
            return;
        }

        $texts = [$title];
        foreach (DB::table('journey_sections')->where('journey_id', $journeyId)->whereNull('deleted_at')->get(['title', 'tour_data']) as $section) {
            $texts[] = (string) $section->title;
            $tour = $section->tour_data ? json_decode($section->tour_data, true) : null;
            foreach ($tour['stops'] ?? [] as $stop) {
                $texts[] = (string) ($stop['label'] ?? '');
            }
        }

        $terms = [];
        foreach ($texts as $text) {
            foreach (self::words($text) as $word) {
                $terms[mb_substr(mb_strtolower($word), 0, 100)] = true;
            }
        }

        DB::table('journey_search_terms')->where('journey_id', $journeyId)->delete();
        // insertOrIgnore: Die Datenbank hält z. B. „Strasse“ und „Straße“ für dasselbe Wort.
        DB::table('journey_search_terms')->insertOrIgnore(array_map(
            fn ($term) => ['journey_id' => $journeyId, 'term' => (string) $term], array_keys($terms),
        ));
    }
}
