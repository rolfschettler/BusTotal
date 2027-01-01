import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, input, output, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { DocumentService, Payment, PaymentSummary, PaymentsResponse } from '../../core/document.service';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { HelpLinkComponent } from '../../help/help-link.component';
import { formatAmount } from './document-calc';
import { FormErrorsDirective } from '../../shared/form-errors.directive';

/**
 * Zahlungen zu einer festgeschriebenen Rechnung oder Anzahlungsrechnung: Zahlstand, Buchungsliste und Formular „Zahlung erfassen“.
 *
 * Der Beleg bleibt unverändert (GoBD); der Zahlstand ergibt sich aus den Buchungen. Eine Buchung wird nie gelöscht, nur storniert
 * (mit Grund). Buchen und Stornieren dürfen nur Administrator und Buchhaltung (`canBook`, der Server prüft zusätzlich).
 * Kurzes Inline-Formular nach dem Formular-Muster (docs/ClaudeCodePatterns/EditFormPattern.md): .form-area, Labels oben, Leiste
 * `.form-bar-static`.
 */
@Component({
  selector: 'app-document-payments',
  imports: [FormErrorsDirective, DatePipe, ReactiveFormsModule, RouterLink, HelpLinkComponent],
  templateUrl: './document-payments.component.html',
})
export class DocumentPaymentsComponent implements OnInit {
  private api = inject(DocumentService);
  private fb = inject(FormBuilder);

  documentId = input.required<string>();
  canBook = input(false);
  /** Die gefüllte Taste steht schon im Kasten „Nächster Schritt“: hier bleibt sie ungefüllt (genau eine je Seite). */
  primaryElsewhere = input(false);
  /** Unterwegs bar Gezahltes: Der Betrag hier enthält es noch, „Zu zahlen“ auf dem Beleg nicht mehr. */
  withCash = input(false);
  /** Nach jeder Buchung: Der Beleg lädt seinen Zahlstand neu (Liste und Kopf zeigen ihn). */
  changed = output<void>();

  data = signal<PaymentsResponse | null>(null);
  loading = signal(true);
  saving = signal(false);
  message = signal<{ ok: boolean; text: string } | null>(null);
  fieldError = signal<Record<string, string>>({});
  formOpen = signal(false);
  submitted = signal(false);
  /** Buchung, deren Storno-Grund gerade erfragt wird */
  cancelling = signal<string | null>(null);
  cancelReason = signal('');

  readonly amountText = formatAmount;
  summary = computed(() => this.data()?.summary ?? null);

  form = this.fb.nonNullable.group({
    kind: ['eingang' as Payment['kind']],
    paid_on: [this.today(), Validators.required],
    amount: [null as number | null, [Validators.required, Validators.min(0.01)]],
    method: ['ueberweisung'],
    reference: [''],
    note: [''],
  });

  ngOnInit() {
    this.load();
  }

  private today(): string {
    const d = new Date();
    return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`;
  }

  private load() {
    this.loading.set(true);
    this.api.payments(this.documentId()).subscribe({
      next: (r) => {
        this.data.set(r);
        this.loading.set(false);
      },
      error: (e: HttpErrorResponse) => {
        this.loading.set(false);
        this.message.set({ ok: false, text: httpErrorText(e, 'Die Zahlungen konnten nicht geladen werden.') });
      },
    });
  }

  kindLabel(k: Payment['kind']): string {
    return this.data()?.kinds.find((x) => x.value === k)?.label ?? k;
  }
  methodLabel(m: string): string {
    return this.data()?.methods.find((x) => x.value === m)?.label ?? m;
  }
  /** Rückzahlungen mit Minuszeichen, damit die Richtung sofort auffällt. */
  signed(p: Payment): string {
    return (p.kind === 'rueckzahlung' ? '−' : '') + formatAmount(p.amount);
  }

  /** Guthaben-Rechnung: Das Geld fließt zum Kunden. Die Anzeige nennt das beim Namen, statt Minusbeträge zu zeigen. */
  refund(s: PaymentSummary): boolean {
    return Number(s.payable) < 0;
  }
  unsigned(s: PaymentSummary, value: string): number {
    const n = Number(value);
    return this.refund(s) ? Math.abs(n) : n;
  }

  // ---------- Formular ----------

  /** Was der Kunde zurückbekommt: sein Guthaben, oder was er auf einen stornierten Beleg bezahlt hat. */
  owed(s: PaymentSummary): number {
    return s.state === 'guthaben' ? Number(s.credit) : s.state === 'storniert' ? Math.max(0, Number(s.paid)) : 0;
  }

  /** Ist noch etwas zu buchen (Geld erwartet oder zurückzuzahlen)? */
  due(s: PaymentSummary): boolean {
    return s.state === 'offen' || s.state === 'teilweise' || this.owed(s) > 0;
  }

  /** Was sich noch buchen lässt (gleiche Regel wie PaymentService::record): Eingang, solange etwas offen ist, Rückzahlung, solange Geld da ist. */
  possibleKinds = computed(() => {
    const s = this.summary();
    if (!s || s.settled_by) return [];
    const paid = Number(s.paid);
    const payable = s.state === 'storniert' ? 0 : Number(s.payable);
    const can = { eingang: payable - paid > 0.004, rueckzahlung: paid - Math.min(0, payable) > 0.004 };
    return (this.data()?.kinds ?? []).filter((k) => can[k.value]);
  });
  onlyRefund = computed(() => this.possibleKinds().length === 1 && this.possibleKinds()[0].value === 'rueckzahlung');

  openForm() {
    // Bei einem Guthaben ist die Rückzahlung vorbelegt
    const credit = Number(this.summary()?.credit ?? 0);
    const kinds = this.possibleKinds();
    this.form.reset({ kind: credit > 0 ? 'rueckzahlung' : kinds[0].value, paid_on: this.today(), amount: null, method: 'ueberweisung', reference: '', note: '' });
    // Gibt es nichts zu wählen, ist die Art nur Anzeige
    this.form.controls.kind[kinds.length > 1 ? 'enable' : 'disable']();
    this.onKindChange();
    this.fieldError.set({});
    this.submitted.set(false);
    this.message.set(null);
    this.formOpen.set(true);
  }

  closeForm() {
    this.formOpen.set(false);
  }

  /** Bei „Rückzahlung“ ist der Betrag nicht mehr mit dem offenen Betrag vorbelegt, sondern leer. */
  onKindChange() {
    const paid = Number(this.summary()?.paid ?? 0);
    const open = Number(this.summary()?.open ?? 0);
    const back = Number(this.summary()?.credit ?? 0) || paid;
    this.form.controls.amount.setValue(this.form.controls.kind.value === 'eingang' ? (open > 0 ? open : null) : back > 0 ? back : null);
  }

  invalid(name: 'paid_on' | 'amount'): boolean {
    return (this.submitted() && this.form.controls[name].invalid) || !!this.fieldError()[name];
  }

  save() {
    this.submitted.set(true);
    this.fieldError.set({});
    if (this.form.invalid) return;
    const v = this.form.getRawValue();
    this.saving.set(true);
    this.api
      .addPayment(this.documentId(), {
        kind: v.kind,
        paid_on: v.paid_on,
        amount: Number(v.amount),
        method: v.method,
        reference: v.reference.trim() || null,
        note: v.note.trim() || null,
      })
      .subscribe({
        next: (r) => {
          this.saving.set(false);
          this.data.set(r);
          this.formOpen.set(false);
          this.message.set({ ok: true, text: v.kind === 'eingang' ? 'Zahlung gespeichert.' : 'Rückzahlung gespeichert.' });
          this.changed.emit();
        },
        error: (e: HttpErrorResponse) => {
          this.saving.set(false);
          const fe = fieldErrors(e);
          this.fieldError.set(fe);
          // Fehler zu einem Feld stehen am Feld, alles andere (z. B. kein Recht, Server weg) als Meldung
          if (Object.keys(fe).length === 0) this.message.set({ ok: false, text: httpErrorText(e, 'Die Zahlung konnte nicht gespeichert werden.') });
        },
      });
  }

  // ---------- Stornieren ----------

  startCancel(p: Payment) {
    this.cancelling.set(p.id);
    this.cancelReason.set('');
    this.message.set(null);
  }

  confirmCancel(p: Payment) {
    const reason = this.cancelReason().trim();
    if (!reason) {
      this.message.set({ ok: false, text: 'Bitte einen Grund für die Stornierung angeben.' });
      return;
    }
    this.api.cancelPayment(this.documentId(), p.id, reason).subscribe({
      next: (r) => {
        this.data.set(r);
        this.cancelling.set(null);
        this.message.set({ ok: true, text: 'Buchung storniert.' });
        this.changed.emit();
      },
      error: (e: HttpErrorResponse) => this.message.set({ ok: false, text: httpErrorText(e, 'Die Buchung konnte nicht storniert werden.') }),
    });
  }
}
