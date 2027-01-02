<?php

namespace App\Http\Requests;

use App\Enums\DocumentType;
use App\Enums\TripKind;
use App\Enums\VehicleType;
use App\Models\Document;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/** Eingaberegeln für Belege (Entwurf anlegen und ändern). Strengere Prüfungen gibt es erst beim Festschreiben. */
class DocumentRequest extends FormRequest
{
    // Wer darf überhaupt? Das regelt schon die Route (role:...), hier immer ja.
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        // Beim Anlegen steht die Belegart in der Anfrage, beim Ändern am Beleg.
        $type = $this->isMethod('POST') ? DocumentType::tryFrom((string) $this->input('type')) : $this->route('document')?->type;

        return [
            // Die Belegart steht beim Anlegen fest und kann später nicht geändert werden.
            'type' => [$this->isMethod('POST') ? 'required' : 'prohibited', Rule::enum(DocumentType::class),
                // Eine Anzahlungsrechnung gehört immer zu einem Auftrag (convert), sonst zöge sie keine Rechnung ab.
                Rule::notIn([DocumentType::Anzahlung->value])],
            'customer_id' => ['nullable', 'uuid', Rule::exists('customers', 'id')->whereNull('deleted_at')],
            'subject' => ['nullable', 'string', 'max:255'],
            'intro_text' => ['nullable', 'string', 'max:10000'],
            'footer_text' => ['nullable', 'string', 'max:10000'],
            'notes' => ['nullable', 'string', 'max:10000'],
            'document_date' => ['nullable', 'date'],
            'service_date_from' => [$type?->requiresServiceDate() ? 'required' : 'nullable', 'date'],
            'service_date_to' => $type?->requiresReturnDate() ? ['required', 'date', 'after_or_equal:service_date_from'] : ['nullable', 'date'],
            // Nur bei einem Beleg von Hand, sonst kommen beide aus der Streckenplanung
            'pickup_place' => ['sometimes', 'nullable', 'string', 'max:255'],
            'destination' => ['sometimes', 'nullable', 'string', 'max:255'],
            // Nur bei einer Fahrt mit Festpreis, solange nichts zugesagt ist
            'one_way' => ['sometimes', 'boolean'],
            'abroad' => ['sometimes', 'boolean'],
            'vehicle_type' => ['sometimes', 'required', Rule::enum(VehicleType::class)],
            'buses' => ['sometimes', 'required', 'integer', 'min:1', 'max:20'],
            'payment_term_days' => ['nullable', 'integer', 'min:0', 'max:365'],

            'lines' => ['present', 'array', 'max:200'],
            'lines.*.title' => ['required', 'string', 'max:255'],
            'lines.*.description' => ['nullable', 'string', 'max:5000'],
            'lines.*.quantity' => ['required', 'numeric', 'not_in:0', 'between:-9999999,9999999'],
            'lines.*.unit' => ['nullable', 'string', 'max:20'],
            'lines.*.trip_kind' => ['nullable', Rule::enum(TripKind::class)],
            'lines.*.unit_price' => ['required', 'numeric', 'between:-9999999,9999999'],
            'lines.*.tax_rate' => ['required', 'numeric', 'between:0,100'],
            'lines.*.tax_note' => ['nullable', 'string', 'max:255'],
            // Abschnitt und Fahrzeugtyp der Position (gesetzt vom Server, das Formular reicht sie nur durch)
            'lines.*.journey_section_id' => ['nullable', 'uuid', 'exists:journey_sections,id'],
            'lines.*.vehicle_type' => ['nullable', Rule::enum(VehicleType::class)],
            // Herkunft aus der Rückerfassung (ebenfalls nur durchgereicht)
            'lines.*.source_ref' => ['nullable', 'string', 'max:80'],
        ];
    }

    public function messages(): array
    {
        // Von Hand angelegt wird nur eine Rechnung ohne Fahrt; beim Ändern entscheidet der Beleg
        $document = $this->route('document') ?? (new Document)->forceFill(['type' => DocumentType::tryFrom((string) $this->input('type'))]);

        return [
            'type.prohibited' => 'Die Belegart kann nachträglich nicht geändert werden.',
            'type.not_in' => 'Eine Anzahlungsrechnung erstellen Sie aus der Auftragsbestätigung.',
            'service_date_from.required' => $document->missingDateText(),
            'service_date_to.required' => 'Bitte das Rückkehrdatum angeben. Bei einer Tagesfahrt ist es der Tag der Abreise.',
            'service_date_to.after_or_equal' => 'Die Rückkehr liegt vor der Abreise.',
            'vehicle_type.required' => 'Bitte den Fahrzeugtyp wählen.',
            'buses.*' => 'Bitte 1 bis 20 Busse angeben.',
            'customer_id.exists' => 'Dieser Kunde existiert nicht oder ist archiviert.',
            'lines.*.title.required' => 'Bitte jede Position bezeichnen.',
            'lines.*.quantity.required' => 'Bitte eine Menge angeben.',
            'lines.*.quantity.not_in' => 'Die Menge darf nicht 0 sein.',
            'lines.*.unit_price.required' => 'Bitte einen Einzelpreis angeben.',
            'lines.*.tax_rate.required' => 'Bitte einen Steuersatz angeben.',
            'lines.*.trip_kind.enum' => 'Unbekannte Fahrtart.',
        ];
    }
}
