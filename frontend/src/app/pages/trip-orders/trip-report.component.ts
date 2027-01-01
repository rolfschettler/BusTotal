import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { Component, ElementRef, OnInit, computed, inject, signal } from '@angular/core';
import { FormArray, FormBuilder, FormGroup, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { EmptyDateDirective } from '../../shared/empty-date.directive';
import { BackNavigation } from '../../core/back-navigation.service';
import { ConfirmService } from '../../core/confirm.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { DocumentService } from '../../core/document.service';
import { ReportBorder, ReportCost, ReportExtra, ReportInput, ReportTime, TripReportData, TripReportService } from '../../core/trip-report.service';
import { billingQuery, statusBadge, tripStepLink } from '../../core/trip-order.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { TripOrderStepsComponent } from './trip-order-steps.component';
import { NextAction, nextStepAction, reportAction } from './trip-order-steps';
import { completeSummary, drivenKm, drivenTotal, kmBetween, plannedText, plannedValue } from './trip-report';

/**
 * Rückerfassung (Formular-Muster): das Erfassungsblatt des Fahrers in derselben Reihenfolge abtippen. Speichern geht beliebig
 * oft; „Rückerfassung abschließen“ speichert und schließt ab. Danach ist die Seite gesperrt, bis jemand die Rückerfassung zurücknimmt.
 */
@Component({
  selector: 'app-trip-report',
  imports: [FormErrorsDirective, DatePipe, ReactiveFormsModule, RouterLink, HelpLinkComponent, TripOrderStepsComponent, EmptyDateDirective],
  templateUrl: './trip-report.component.html',
  host: { class: 'form-page form-page-record' },
})
export class TripReportComponent implements OnInit {
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private api = inject(TripReportService);
  private documents = inject(DocumentService);
  invoicing = signal(false);
  private fb = inject(FormBuilder);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private backNav = inject(BackNavigation);
  private confirm = inject(ConfirmService);

  id = '';
  data = signal<TripReportData | null>(null);
  loading = signal(true);
  saving = signal(false);
  message = signal<{ ok: boolean; text: string; missing?: boolean } | null>(null);
  fieldErrors = signal<Record<string, string>>({});
  /** „Es fehlen Pflichtangaben“ verschwindet, sobald alle roten Felder ausgefüllt sind */
  shownMessage = computed(() => {
    const m = this.message();
    return m?.missing && !Object.keys(this.fieldErrors()).length ? null : m;
  });

  readonly badge = statusBadge;
  readOnly = computed(() => !this.data()?.report.editable);
  done = computed(() => this.data()?.order.status === 'erledigt' && this.data()?.order.billing_status !== 'abgerechnet');

  form = this.fb.group({
    legs: this.fb.array<FormGroup>([]),
    borders: this.fb.array<FormGroup>([]),
    extras: this.fb.array<FormGroup>([]),
    costs: this.fb.array<FormGroup>([]),
    actual_passengers: [''],
    driven_km: [null as number | null],
    report_notes: [''],
  });

  /** Zeilen „Zeiten und Kilometer“ einer Strecke */
  times(leg: number): FormArray<FormGroup> {
    return this.form.controls.legs.at(leg).controls['times'] as FormArray<FormGroup>;
  }

  list(name: 'borders' | 'extras' | 'costs'): FormArray<FormGroup> {
    return this.form.controls[name];
  }

  ngOnInit() {
    this.id = this.route.snapshot.paramMap.get('id') ?? '';
    this.api.get(this.id).subscribe({
      next: (d) => {
        this.loading.set(false);
        this.apply(d);
        if (d.report.saved && d.report.due) this.showMissing();
      },
      error: () => void this.router.navigate(['/fahrtauftraege']),
    });
  }

  // ---------- Zeilen ----------

  private timeRow(r?: Partial<ReportTime>) {
    return this.fb.group({
      event: [r?.event ?? ''], date: [r?.date ?? ''], place: [r?.place ?? ''], time: [r?.time ?? ''], km: [r?.km ?? null], leg: [r?.leg ?? ''],
    });
  }

  private borderRow(r?: ReportBorder) {
    return this.fb.group({ country: [r?.country ?? ''], km_in: [r?.km_in ?? null], km_out: [r?.km_out ?? null], source: [r?.source ?? 'fahrer'] });
  }

  private extraRow(r?: ReportExtra) {
    return this.fb.group({
      title: [r?.title ?? ''], quantity: [r?.quantity ?? ''], place: [r?.place ?? ''], amount: [r?.amount == null ? null : Number(r.amount)],
      payment: [r?.payment ?? 'rechnung'], tax_rate: [r ? Number(r.tax_rate) : (this.data()?.choices.default_tax_rate ?? 19)],
    });
  }

  private costRow(r?: ReportCost) {
    return this.fb.group({
      category: [r?.category ?? 'maut'], amount: [r?.amount == null ? null : Number(r.amount)], receipt_no: [r?.receipt_no ?? ''],
      travel_service: [r?.travel_service ?? false], charge_customer: [r?.charge_customer ?? true],
    });
  }

  /** Fahrt ins Ausland: km-Stand auch dort, wo die Gäste ein- und aussteigen (Wechsel zwischen leer und mit Fahrgästen) */
  boardingRow(leg: number, i: number): boolean {
    const rows = this.times(leg).controls;
    const home = (n: number) => rows[n]?.get('leg')?.value === 'betriebshof';
    return !!this.data()?.report.abroad && i > 0 && i < rows.length - 1 && home(i) !== home(i + 1);
  }

  /** Bei Fremdunternehmern gibt es keinen eigenen km-Stand */
  kmRequired(end: boolean): boolean {
    return end && !this.readOnly() && !this.data()?.order.external_company;
  }

  /** Neue Zwischenzeile vor der letzten: Die letzte Zeile bleibt das Ende der Fahrt. */
  addTime(leg: number) {
    const times = this.times(leg);
    times.insert(Math.max(0, times.length - 1), this.timeRow({ leg: 'befoerderung' }));
    times.markAsDirty();
  }

  removeTime(leg: number, i: number) {
    this.times(leg).removeAt(i);
    this.times(leg).markAsDirty();
  }

  add(name: 'borders' | 'extras' | 'costs') {
    this.list(name).push(name === 'borders' ? this.borderRow() : name === 'extras' ? this.extraRow() : this.costRow());
    this.list(name).markAsDirty();
  }

  remove(name: 'borders' | 'extras' | 'costs', i: number) {
    this.list(name).removeAt(i);
    this.list(name).markAsDirty();
  }

  /** Die Kostenart bestimmt die Vorbelegung beider Häkchen: Treibstoff und Reparatur trägt der Betrieb selbst. */
  categoryChanged(i: number) {
    const row = this.list('costs').at(i);
    const category = this.data()?.choices.categories.find((c) => c.value === row.value.category);
    row.patchValue({ travel_service: category?.travel_service ?? false, charge_customer: category?.charge_customer ?? true });
  }

  driven(leg: number): number | null {
    return drivenKm(this.times(leg).getRawValue() as ReportTime[]);
  }

  drivenAll(): number | null {
    return drivenTotal(this.form.controls.legs.getRawValue() as { times: ReportTime[] }[]);
  }

  planned(leg: number, i: number): string {
    const row = this.times(leg).at(i).getRawValue() as ReportTime;
    return plannedText(this.data()?.report.legs[leg]?.planned_times ?? {}, row.event, row.date);
  }

  /** Klick auf „geplant 07:30“: Die Fahrt lief wie geplant, Datum und Uhrzeit kommen in die Zeile. */
  takePlanned(leg: number, i: number) {
    const row = this.times(leg).at(i);
    const value = plannedValue(this.data()?.report.legs[leg]?.planned_times ?? {}, (row.getRawValue() as ReportTime).event);
    if (!value || this.readOnly()) return;
    row.patchValue(value);
    row.markAsDirty();
  }

  abroad(i: number): number | null {
    const row = this.list('borders').at(i).getRawValue() as ReportBorder;
    return kmBetween(row.km_in, row.km_out);
  }

  // ---------- Laden und Speichern ----------

  private apply(d: TripReportData) {
    this.data.set(d);
    this.fieldErrors.set({});
    const fill = (name: 'legs' | 'borders' | 'extras' | 'costs', rows: FormGroup[]) => {
      const list: FormArray<FormGroup> = this.form.controls[name];
      list.clear({ emitEvent: false });
      for (const row of rows) list.push(row, { emitEvent: false });
    };
    fill('legs', d.report.legs.map((l) => this.fb.group({ id: [l.id], times: this.fb.array(l.times.map((r) => this.timeRow(r))) })));
    fill('borders', d.report.borders.map((r) => this.borderRow(r)));
    fill('extras', d.report.extras.map((r) => this.extraRow(r)));
    fill('costs', d.report.costs.map((r) => this.costRow(r)));
    this.form.patchValue({ actual_passengers: d.report.actual_passengers ?? '', driven_km: d.report.driven_km ?? null, report_notes: d.report.report_notes ?? '' }, { emitEvent: false });
    this.form.markAsPristine();
    if (d.report.editable) this.form.enable({ emitEvent: false });
    else this.form.disable({ emitEvent: false });
  }

  /** Die Eingaben wie der Server sie bekommt: leere Texte als null, ganz leere Zusatzzeilen entfallen. */
  private toInput(): ReportInput {
    const v = this.form.getRawValue();
    const clean = <T>(row: object) =>
      Object.fromEntries(Object.entries(row).map(([k, x]) => [k, typeof x === 'string' ? x.trim() || null : x])) as T;
    return {
      actual_passengers: v.actual_passengers?.trim() || null,
      ...(this.data()?.report.asks_driven_km ? { driven_km: v.driven_km } : {}),
      report_notes: v.report_notes?.trim() || null,
      legs: (v.legs as { id: string; times: object[] }[]).map((l) => ({ id: l.id, times: l.times.map((r) => clean<ReportTime>(r)) })),
      borders: v.borders.map((r) => clean<ReportBorder>(r as object)).filter(this.filled.borders),
      extras: v.extras.map((r) => clean<ReportExtra>(r as object)).filter(this.filled.extras),
      costs: v.costs.map((r) => clean<ReportCost>(r as object)).filter(this.filled.costs),
    };
  }

  /** Welche Zusatzzeilen etwas enthalten und gespeichert werden */
  private readonly filled = {
    borders: (r: ReportBorder) => !!r.country || r.km_in !== null || r.km_out !== null,
    extras: (r: ReportExtra) => !!r.title || r.amount !== null || !!r.quantity || !!r.place,
    // Eine gewählte Art ohne Betrag bleibt stehen und wird rot, statt still zu verschwinden
    // „An Kunden weiterberechnen“ ist vorgewählt und macht eine leere Zeile nicht zur Eingabe
    costs: (r: ReportCost) => r.amount !== null || !!r.receipt_no || r.category !== 'maut' || r.travel_service,
  };

  /** Der Server zählt die Zeilen ohne die leeren: zurück auf die Zeile im Formular */
  private rowErrors(errors: Record<string, string>): Record<string, string> {
    const v = this.form.getRawValue();
    const kept = (name: 'borders' | 'extras' | 'costs') =>
      v[name].map((r, i) => ({ r: Object.fromEntries(Object.entries(r as object).map(([k, x]) => [k, typeof x === 'string' ? x.trim() || null : x])), i }))
        .filter(({ r }) => (this.filled[name] as (row: unknown) => boolean)(r)).map(({ i }) => i);
    return Object.fromEntries(Object.entries(errors).map(([key, text]) => {
      const [name, i, ...rest] = key.split('.');
      if (name !== 'borders' && name !== 'extras' && name !== 'costs') return [key, text];
      return [[name, kept(name)[+i] ?? i, ...rest].join('.'), text];
    }));
  }

  save() {
    if (this.saving() || this.readOnly()) return;
    this.saving.set(true);
    this.api.save(this.id, this.toInput()).subscribe({
      next: (d) => {
        this.saving.set(false);
        this.apply(d);
        // Während der Fahrt fehlt das Ende noch zu Recht, danach ist es ein Fehler
        if (!d.report.due || !this.showMissing('Gespeichert. ')) this.notify(true, 'Gespeichert.');
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Speichern fehlgeschlagen.'),
    });
  }

  /** Leere Pflichtfelder rot, oben die Liste dazu; welche es sind, sagt der Server. Falsch, wenn nichts fehlt. */
  private showMissing(before = ''): boolean {
    const r = this.data()?.report;
    if (!r?.editable || !r.missing.length) return false;
    this.fieldErrors.set({ ...r.missing_fields });
    this.notify(false, `${before}Es fehlen Pflichtangaben: ${r.missing.join(', ')}.`, true);
    return true;
  }

  /** Erst speichern, dann nachfragen und abschließen. So prüft der Server genau das, was zu sehen ist. */
  complete() {
    if (this.saving() || this.readOnly()) return;
    this.saving.set(true);
    this.api.save(this.id, this.toInput()).subscribe({
      next: async (d) => {
        this.saving.set(false);
        this.apply(d);
        if (this.showMissing('Gespeichert. ')) return;
        const warnings = d.report.warnings.length ? `\n\nHinweise:\n${d.report.warnings.map((w) => `• ${w}`).join('\n')}` : '';
        const ok = await this.confirm.ask({
          title: 'Rückerfassung abschließen',
          message: completeSummary(d.report, !!d.order.number) + warnings,
          confirmLabel: 'Abschließen',
          cancelLabel: 'Noch nicht',
        });
        if (!ok) return;
        this.saving.set(true);
        this.api.complete(this.id).subscribe({
          next: (done) => {
            this.saving.set(false);
            this.apply(done);
            this.notify(true, 'Die Fahrt ist rückerfasst.');
          },
          error: (e: HttpErrorResponse) => this.fail(e, 'Die Fahrt konnte nicht abgeschlossen werden.'),
        });
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Speichern fehlgeschlagen.'),
    });
  }

  async reopen() {
    const ok = await this.confirm.ask({
      title: 'Rückerfassung zurücknehmen',
      message: 'Der Fahrtauftrag steht danach wieder auf „Ausgegeben“. Ihre Eingaben bleiben erhalten und lassen sich ändern.',
      confirmLabel: 'Zurücknehmen',
      enterConfirms: true,
    });
    if (!ok) return;
    this.api.reopen(this.id).subscribe({
      next: (d) => {
        this.apply(d);
        this.notify(true, 'Rückerfassung zurückgenommen.');
      },
      error: (e: HttpErrorResponse) => this.notify(false, httpErrorText(e, 'Die Rückerfassung konnte nicht zurückgenommen werden.')),
    });
  }

  /** „Zurück“ oben. Nach ungespeicherten Änderungen fragt `canLeave`. */
  back() {
    void this.backNav.back(`/fahrtauftraege/${this.id}`);
  }

  canLeave = useFormPage({
    unsaved: () => !!this.data() && !this.readOnly() && this.form.dirty,
    save: () => {
      if (this.data() && this.form.dirty) this.save(); // save() prüft selbst, ob gesperrt ist oder schon gespeichert wird
    },
  });

  /** Die eine Taste im Kasten „Nächster Schritt“ */
  nextAction(): NextAction | null {
    const d = this.data();
    // Abgeschlossen: weiter zur Rechnung oder Zahlung, wie im Fahrtauftrag
    if (d?.order.next_step) return nextStepAction(d.order, { dirty: false, readOnly: true });
    // Zu früh geöffnet: sagen, ab wann es geht, sonst wirkt das gesperrte Blatt wie ein Fehler
    const from = d?.order.date_from;
    if (d && from && !d.report.editable && !d.order.cancelled_at && d.order.status !== 'erledigt' && from > new Date().toLocaleDateString('sv-SE')) {
      return { kind: 'wait', text: `Die Fahrt ist erst am ${from.split('-').reverse().join('.')}. Ab diesem Tag können Sie hier eintragen, was der Fahrer aufgeschrieben hat.` };
    }
    return d ? reportAction({ readOnly: this.readOnly(), dirty: this.form.dirty, missing: d.report.missing.length }) : null;
  }

  /** Rechnung als Entwurf anlegen und gleich öffnen. Der Umweg über die Auftragsbestätigung entfällt. */
  createInvoice(from: string) {
    if (this.invoicing()) return;
    this.invoicing.set(true);
    this.documents.convert(from, 'rechnung').subscribe({
      next: (d) => {
        this.invoicing.set(false);
        void this.router.navigate(['/belege', d.id]);
      },
      error: (e: HttpErrorResponse) => {
        this.invoicing.set(false);
        this.notify(false, httpErrorText(e, 'Die Rechnung konnte nicht erstellt werden.'));
      },
    });
  }

  doNext(kind: NextAction['kind']) {
    if (kind === 'save') this.save();
    else if (kind === 'complete') this.complete();
    else if (kind === 'open') {
      const o = this.data()!.order;
      if (o.next_step?.create_from) return this.createInvoice(o.next_step.create_from);
      void this.router.navigate(tripStepLink(o), { queryParams: billingQuery(o.next_step?.step, o.customer_id, o.date_from), fragment: o.next_step?.step === 'zahlung' ? 'zahlungen' : undefined });
    }
    else this.showMissing(); // springt zum ersten roten Feld (appFormErrors)
  }

  cancel() {
    const d = this.data();
    if (d) this.apply(d);
    this.message.set(null);
  }

  private fail(e: HttpErrorResponse, fallback: string) {
    this.saving.set(false);
    const errors = fieldErrors(e);
    this.fieldErrors.set(this.rowErrors(errors));
    this.notify(false, errors['report'] ?? httpErrorText(e, fallback));
  }

  private notify(ok: boolean, text: string, missing = false) {
    this.message.set({ ok, text, missing });
    this.host.nativeElement.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
}
