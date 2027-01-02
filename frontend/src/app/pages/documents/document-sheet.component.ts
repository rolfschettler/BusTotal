import { DatePipe } from '@angular/common';
import { Component, computed, input, output } from '@angular/core';
import { BusDocument, DocumentLine, isWithoutTrip } from '../../core/document.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { formatDuration, formatKm } from '../route-planning/route-planning-view';
import { daySpan } from './day-rate-suggestion';
import { deductionNote, formatAmount, formatCents, summarize } from './document-calc';
import { lineGroupTitle, sectionHeading } from './line-group';

/** „So., 15.11.2026“ */
export function weekdayDate(iso: string): string {
  return new Date(`${iso.slice(0, 10)}T00:00:00`).toLocaleDateString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', year: 'numeric' });
}

/**
 * Das Belegblatt: ein festgeschriebener Beleg als reine Anzeige (Formular-Muster, „Belegblatt“). Oben Kunde, Reise und Betrag,
 * darunter Betreff, Texte, Positionen und direkt darunter die Summen. Was leer ist, erscheint nicht.
 */
@Component({
  selector: 'app-document-sheet',
  imports: [DatePipe, HelpLinkComponent],
  templateUrl: './document-sheet.component.html',
  host: { class: 'sheet' },
})
export class DocumentSheetComponent {
  doc = input.required<BusDocument>();
  /** Bezeichnungen der Fahrtarten (aus den Preiseinstellungen; ohne Recht darauf leer) */
  tripKinds = input<{ value: string; label: string }[]>([]);
  /** Klick auf einen anderen Beleg (abgezogene Anzahlung) */
  openDocument = output<{ id: string; event: MouseEvent }>();

  readonly formatCents = formatCents;
  readonly amount = formatAmount;
  readonly duration = formatDuration;
  readonly sectionHeading = sectionHeading;
  readonly weekday = weekdayDate;
  km = (kilometers: number) => formatKm(kilometers * 1000);
  /** Betrag mit umgekehrtem Vorzeichen: Ein Abzug steht als „−357,00 €“, bei einem Storno als positiver Betrag. */
  minus = (v: string) => formatCents(-Math.round(Number(v) * 100));

  /** Empfänger, wie er beim Festschreiben gespeichert wurde */
  party = computed(() => {
    const d = this.doc();
    return {
      name: d.recipient?.name ?? d.customer?.display_name ?? '',
      street: d.recipient?.street ?? '',
      place: [d.recipient?.postal_code, d.recipient?.city].filter(Boolean).join(' '),
      number: d.recipient?.customer_number ?? d.customer?.customer_number ?? '',
    };
  });

  withoutTrip = computed(() => isWithoutTrip(this.doc()));

  /** „Tagesfahrt“ oder „3 Tage“ */
  duration_days = computed(() => {
    const d = this.doc();
    if (!d.service_date_from) return '';
    const days = daySpan(d.service_date_from, d.service_date_to ?? '') ?? 1;
    return days <= 1 ? 'Tagesfahrt' : `${days} Tage`;
  });

  totals = computed(() => summarize(this.doc().lines ?? []));
  deductions = computed(() => this.doc().deductions ?? []);
  /** Unterwegs bar an den Fahrer bezahlt */
  cash = computed(() => Math.round(Number(this.doc().cash_paid ?? 0) * 100));
  /** Vom Brutto geht etwas ab (Anzahlung oder Barzahlung) */
  reduced = computed(() => this.deductions().length > 0 || this.cash() > 0);
  payable = computed(() => this.totals().gross - this.deductions().reduce((sum, d) => sum + Math.round(Number(d.gross) * 100), 0) - this.cash());
  /** Mehr angezahlt als berechnet: „Guthaben“ mit positivem Betrag statt eines negativen Zahlbetrags. */
  hasCredit = computed(() => this.doc().type === 'rechnung' && this.reduced() && this.payable() < 0);
  /** Durch Anzahlungen ist nichts mehr zu zahlen: kein Zahlungsziel, keine Fälligkeit. */
  nothingDue = computed(() => this.reduced() && this.payable() <= 0);
  due = computed(() => (this.hasCredit() ? -this.payable() : this.payable()));
  dueLabel = computed(() => (this.hasCredit() ? 'Guthaben' : this.reduced() ? 'Zu zahlen' : 'Betrag brutto'));
  readonly deductionNote = deductionNote;

  rows = computed(() => {
    const d = this.doc();
    const lines = d.lines ?? [];
    const net = this.totals().lineNet;
    return lines.map((line, i) => ({
      line,
      group: lineGroupTitle(d.journey?.sections, lines, i),
      quantity: `${Number(line.quantity).toLocaleString('de-DE', { maximumFractionDigits: 3 })} ${line.unit}`,
      tax: `${Number(line.tax_rate).toLocaleString('de-DE')} %`,
      net: net[i],
      note: this.note(line),
    }));
  });

  private note(line: DocumentLine): string {
    const kind = this.tripKinds().find((k) => k.value === line.trip_kind)?.label;
    return [kind, line.tax_note].filter(Boolean).join(' · ');
  }
}
