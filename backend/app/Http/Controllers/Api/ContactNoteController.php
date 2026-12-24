<?php

namespace App\Http\Controllers\Api;

use App\Enums\DocumentStatus;
use App\Enums\DocumentType;
use App\Http\Controllers\Controller;
use App\Models\ContactNote;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Kontakte zu einem festgeschriebenen Angebot: Hat der Kunde reagiert, wann wird nachgefasst. Lesen und Eintragen:
 * Administrator, Disponent, Buchhaltung. Einträge werden nie geändert oder gelöscht.
 */
class ContactNoteController extends Controller
{
    /** Tage bis zur Wiedervorlage, wenn nichts anderes eingetragen ist (ab Kontakt) */
    public const FOLLOW_UP_DAYS = 7;

    public function index(Document $document): JsonResponse
    {
        return response()->json($this->payload($document));
    }

    public function store(Request $request, Document $document): JsonResponse
    {
        if ($document->type !== DocumentType::Angebot || $document->status !== DocumentStatus::Festgeschrieben || $document->cancelled_by_id !== null) {
            throw ValidationException::withMessages(['document' => 'Kontakte lassen sich nur zu einem festgeschriebenen Angebot eintragen. Schreiben Sie das Angebot zuerst fest.']);
        }

        $data = $request->validate([
            'contacted_on' => ['required', 'date_format:Y-m-d', 'before_or_equal:today'],
            'channel' => ['required', Rule::in(array_keys(ContactNote::CHANNELS))],
            'result' => ['required', Rule::in(array_keys(ContactNote::RESULTS))],
            'note' => ['nullable', 'string', 'max:500'],
            'follow_up_on' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:contacted_on'],
        ], [
            'contacted_on.required' => 'Bitte das Datum des Kontakts angeben.',
            'contacted_on.before_or_equal' => 'Der Kontakt kann nicht in der Zukunft liegen.',
            'channel.required' => 'Bitte angeben, wie Sie den Kunden erreicht haben.',
            'result.required' => 'Bitte angeben, wie der Kunde reagiert hat.',
            'follow_up_on.after_or_equal' => 'Die Wiedervorlage darf nicht vor dem Kontakt liegen.',
        ]);

        // Bei „noch offen“ ohne Wiedervorlage: in einer Woche wieder nachfassen. Zu- oder Absage braucht keine.
        $data['follow_up_on'] = $data['result'] === 'offen'
            ? ($data['follow_up_on'] ?? Carbon::parse($data['contacted_on'])->addDays(self::FOLLOW_UP_DAYS)->toDateString())
            : null;

        $document->contactNotes()->create($data + ['created_by' => auth()->id()]);

        return response()->json($this->payload($document), 201);
    }

    /** Die Einträge, neueste zuerst, mit dem Namen des Benutzers und die Auswahllisten für die Oberfläche. */
    private function payload(Document $document): array
    {
        $notes = $document->contactNotes()->orderByDesc('contacted_on')->orderByDesc('created_at')->orderByDesc('id')->get();
        $users = User::whereIn('id', $notes->pluck('created_by')->filter())->pluck('name', 'id');

        return [
            'notes' => $notes->map(fn (ContactNote $n) => [
                'id' => $n->id, 'contacted_on' => $n->contacted_on->toDateString(), 'channel' => $n->channel, 'result' => $n->result,
                'note' => $n->note, 'follow_up_on' => $n->follow_up_on?->toDateString(), 'by' => $users[$n->created_by] ?? null,
            ])->values()->all(),
            'channels' => collect(ContactNote::CHANNELS)->map(fn ($label, $value) => compact('value', 'label'))->values()->all(),
            'results' => collect(ContactNote::RESULTS)->map(fn ($label, $value) => compact('value', 'label'))->values()->all(),
            'follow_up_days' => self::FOLLOW_UP_DAYS,
        ];
    }
}
