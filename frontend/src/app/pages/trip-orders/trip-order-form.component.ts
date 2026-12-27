import { CurrencyPipe, NgTemplateOutlet } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, ElementRef, OnInit, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormArray, FormBuilder, FormGroup, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { EmptyDateDirective } from '../../shared/empty-date.directive';
import { MomentFieldComponent, isCompleteMoment, momentParts } from '../../shared/moment-field.component';
import { NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { catchError, debounceTime, distinctUntilChanged, map, merge, of, Subject, switchMap } from 'rxjs';
import { BackNavigation } from '../../core/back-navigation.service';
import { AuthService } from '../../core/auth.service';
import { ConfirmService } from '../../core/confirm.service';
import { DriverChoice, DriverService } from '../../core/driver.service';
import { useFormPage } from '../../core/form-page';
import { httpErrorText } from '../../core/http-error';
import { ListMemory } from '../../core/list-memory.service';
import { PrintPreviewService } from '../../core/print-preview.service';
import { AvailabilityResult, TripOrder, TripOrderBoarding, TripOrderInput, TripOrderService, TripScope, statusBadge } from '../../core/trip-order.service';
import { VehicleChoice, VehicleService } from '../../core/vehicle.service';
import { HelpLinkComponent } from '../../help/help-link.component';

import { askReason } from '../../shared/reason-modal.component';
import { Choice } from './assignment-choices';
import { AssignmentSelectComponent } from './assignment-select.component';
import { TripLineComponent } from './trip-line.component';
import { TripOrderStepsComponent } from './trip-order-steps.component';
import { AssignmentField, NextAction, issueSummary, missingAssignment, nextStepAction } from './trip-order-steps';
import { fromLocalInput, toLocalInput } from './trip-order-time';

const KEY = 'fahrtauftraege';
const MOMENTS = ['depot_departure_at', 'staging_at', 'departure_at', 'depot_return_at'] as const;

/**
 * Fahrtauftrag nach dem Formular-Muster (docs/ClaudeCodePatterns/EditFormPattern.md), Drittelraster.
 * Hier disponiert der Disponent: Fahrzeug (eigenes oder Fremdunternehmer), Fahrer 1 und 2, Termine, Hinweise. Hinweise des Servers zur
 * Zuweisung (Doppelbelegung, Fristen, Führerschein …) sind Warnungen, nie eine Sperre. Angelegt wird ein Fahrtauftrag hier nie:
 * Er entsteht mit der festgeschriebenen Auftragsbestätigung. Die Buchhaltung darf lesen und drucken, aber nicht ändern.
 */
@Component({
  selector: 'app-trip-order-form',
  imports: [CurrencyPipe, NgTemplateOutlet, ReactiveFormsModule, RouterLink, HelpLinkComponent, TripOrderStepsComponent, EmptyDateDirective, AssignmentSelectComponent, MomentFieldComponent, TripLineComponent],
  templateUrl: './trip-order-form.component.html',
  host: { class: 'form-page form-page-record' },
})
export class TripOrderFormComponent implements OnInit {
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private api = inject(TripOrderService);
  private vehicles = inject(VehicleService);
  private drivers = inject(DriverService);
  private fb = inject(FormBuilder);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private backNav = inject(BackNavigation);
  private auth = inject(AuthService);
  private confirm = inject(ConfirmService);
  private memory = inject(ListMemory);
  private printPreview = inject(PrintPreviewService);
  private modals = inject(NgbModal);
  private destroyRef = inject(DestroyRef);

  canEdit = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  id = '';
  order = signal<TripOrder | null>(null);
  vehicleChoices = signal<VehicleChoice[]>([]);
  driverChoices = signal<DriverChoice[]>([]);
  vehicleOptions = computed<Choice[]>(() => this.vehicleChoices().map((v) => ({ id: v.id, label: `${v.display_name} · ${v.seats} Plätze` })));
  driverOptions = computed<Choice[]>(() => this.driverChoices().map((d) => ({ id: d.id, label: d.display_name })));
  /** Wer im Zeitraum des Formulars belegt oder abwesend ist; null ohne (gültiges) Datum */
  availability = signal<AvailabilityResult | null>(null);
  private applied = new Subject<void>();
  /** Jemand anders hat zwischenzeitlich eingeteilt: Dann hilft nur, den neuen Stand zu laden. */
  conflict = signal(false);
  message = signal<{ ok: boolean; text: string } | null>(null);
  fieldErrors = signal<Record<string, string>>({});
  saving = signal(false);
  issuing = signal(false);
  loading = signal(true);
  formSubmitted = signal(false);

  readonly badge = statusBadge;
  /** Abgesagt, erledigt oder abgerechnet: gesperrt. Ohne Berechtigung zum Ändern ebenfalls. */
  readOnly = computed(() => !this.canEdit() || !!this.order()?.cancelled_at || this.order()?.status === 'erledigt' || this.order()?.billing_status === 'abgerechnet');
  /** Gerade ausgegeben (der Stand zählt: nach dem Zurücknehmen behält der Auftrag seine Nummer, ist aber wieder frei). */
  issued = computed(() => ['ausgegeben', 'erledigt'].includes(this.order()?.status ?? ''));

  // ---------- Reise mit mehreren Strecken ----------
  /** Strecken, zwischen denen der Bus am Ziel bleibt und die sich noch einteilen lassen, diese eingeschlossen */
  private chain = computed(() => (this.order()?.line ?? []).filter((l) => l.in_chain && !l.locked));
  chainCount = computed(() => this.chain().length);
  /** Reicht die gemeinsame Einteilung über alle Strecken der Reise? */
  wholeLine = computed(() => this.chainCount() === (this.order()?.line ?? []).length);
  /** Gelten Bus und Fahrer für alle verbundenen Strecken oder nur für diese? */
  together = signal(false);
  scope = computed<TripScope>(() => (this.together() && this.chainCount() > 1 ? 'chain' : 'leg'));

  setTogether(value: boolean) {
    this.together.set(value);
    // Frei ist jetzt, wer für die ganze Reise oder nur für diese Strecke frei ist
    this.applied.next();
  }

  /** Eine andere Strecke, für die die Änderung auch gilt, ist schon beim Fahrer */
  matesIssued(): boolean {
    return this.scope() === 'chain' && this.assignmentChanged() && this.chain().some((l) => l.id !== this.id && l.status === 'ausgegeben');
  }

  form = this.fb.nonNullable.group({
    title: [''],
    vehicle_id: [''],
    external_company: [''],
    external_plate: [''],
    driver_id: [''],
    driver2_id: [''],
    // Zeitpunkte "JJJJ-MM-TTTHH:MM" (MomentFieldComponent), auch halb ausgefüllt
    depot_departure_at: [''],
    staging_at: [''],
    departure_at: [''],
    depot_return_at: [''],
    passengers: [''],
    /** Zustiegsstellen: weitere Orte unterwegs mit Uhrzeit und Personenzahl, von Hand erfasst */
    boardings: this.fb.array<FormGroup>([]),
    driver_note: [''],
    notes: [''],
    reason: [''],
  });

  get boardings(): FormArray<FormGroup> {
    return this.form.controls.boardings;
  }

  private newBoarding(row?: TripOrderBoarding): FormGroup {
    return this.fb.nonNullable.group({ kind: [row?.kind ?? 'zustieg'], place: [row?.place ?? ''], time: [row?.time ?? ''], passengers: [row?.passengers ?? ''] });
  }

  addBoarding() {
    this.boardings.push(this.newBoarding());
    this.boardings.markAsDirty();
  }

  removeBoarding(i: number) {
    this.boardings.removeAt(i);
    this.boardings.markAsDirty();
  }

  ngOnInit() {
    this.id = this.route.snapshot.paramMap.get('id') ?? '';
    this.memory.follow(KEY, this.id);
    if (this.canEdit()) {
      this.vehicles.choices().subscribe((v) => this.vehicleChoices.set(v));
      this.drivers.choices().subscribe((d) => this.driverChoices.set(d));
    }
    if (this.canEdit()) this.followAvailability();
    this.load();
  }

  /** Die Belegung folgt Abfahrt und Rückkehr schon während der Eingabe. */
  private followAvailability() {
    merge(this.form.valueChanges, this.applied).pipe(
      debounceTime(300),
      map(() => {
        const v = this.form.getRawValue();
        const from = this.startDate();
        const to = momentParts(v.depot_return_at).date;
        // Vor dem Laden, ohne Abfahrt oder mit Rückkehr vor der Abfahrt gibt es keinen Zeitraum zu prüfen
        if (!this.order() || this.readOnly() || !from || (to && to < from)) return null;
        return {
          from, to: to || null, departureAt: fromLocalInput(v.departure_at),
          depotDepartureAt: fromLocalInput(v.depot_departure_at), depotReturnAt: fromLocalInput(v.depot_return_at), except: this.id, scope: this.scope(),
        };
      }),
      distinctUntilChanged((a, b) => JSON.stringify(a) === JSON.stringify(b)),
      // Ohne Antwort fehlt nur der Hinweis in der Auswahl; nach dem Speichern prüft der Server ohnehin.
      switchMap((q) => (q ? this.api.availability(q).pipe(catchError(() => of(null))) : of(null))),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe((a) => this.availability.set(a));
  }

  /** Tag, an dem der Einsatz beginnt, Vorgabe für die übrigen Zeiten */
  startDate(): string {
    return momentParts(this.form.controls.depot_departure_at.value).date;
  }

  /** Der gespeicherte Eintrag, falls er nicht (mehr) in der Auswahl steht */
  current(field: 'vehicle' | 'driver' | 'driver2'): Choice | null {
    const c = this.order()?.[field];
    return c ? { id: c.id, label: c.display_name } : null;
  }

  reloadAfterConflict() {
    this.message.set(null);
    this.load();
  }

  invalid(name: keyof typeof this.form.controls): boolean {
    return (this.formSubmitted() && this.form.controls[name].invalid) || !!this.fieldErrors()[name];
  }

  /** Hinweise des Servers, die an einem Feld hängen. */
  warningsFor(field: 'vehicle' | 'driver' | 'driver2') {
    return (this.order()?.warnings ?? []).filter((w) => w.field === field);
  }

  load() {
    this.loading.set(true);
    this.api.get(this.id).subscribe({
      next: (o) => {
        this.loading.set(false);
        this.apply(o);
      },
      error: () => {
        this.loading.set(false);
        this.router.navigate(['/fahrtauftraege']);
      },
    });
  }

  private apply(o: TripOrder) {
    this.order.set(o);
    this.conflict.set(false);
    // Vorgabe: alle zusammen. Ist schon eine Strecke anders eingeteilt, gilt eine Änderung erst einmal nur hier.
    const chain = this.chain();
    this.together.set(chain.every((l) => l.vehicle === chain[0].vehicle && l.driver === chain[0].driver && l.driver2 === chain[0].driver2));
    this.form.reset(this.toFormValue(o), { emitEvent: false });
    // Die Zustiegsstellen sind eine Liste: nach dem Zurücksetzen neu aufbauen
    this.boardings.clear({ emitEvent: false });
    for (const b of o.boardings ?? []) this.boardings.push(this.newBoarding(b), { emitEvent: false });
    this.form.markAsPristine();
    if (this.readOnly()) this.form.disable({ emitEvent: false });
    else this.form.enable({ emitEvent: false });
    this.applied.next();
  }

  private toFormValue(o: TripOrder) {
    return {
      title: o.title,
      vehicle_id: o.vehicle_id ?? '',
      external_company: o.external_company ?? '',
      external_plate: o.external_plate ?? '',
      driver_id: o.driver_id ?? '',
      driver2_id: o.driver2_id ?? '',
      // Aus der Auftragsbestätigung sind oft nur die Tage bekannt: Dann fehlt nur noch die Uhrzeit
      depot_departure_at: toLocalInput(o.depot_departure_at) || (o.date_from ? `${o.date_from}T` : ''),
      staging_at: toLocalInput(o.staging_at),
      departure_at: toLocalInput(o.departure_at),
      depot_return_at: toLocalInput(o.depot_return_at) || (o.date_from ? `${o.date_to ?? o.date_from}T` : ''),
      passengers: o.passengers ?? '',
      driver_note: o.driver_note ?? '',
      notes: o.notes ?? '',
      reason: '',
    };
  }

  private toInput(): Partial<TripOrderInput> {
    const o = this.order();
    const v = this.form.getRawValue();
    const text = (s: string) => (s.trim() === '' ? null : s.trim());
    return {
      ...(o?.unit_price ? {} : { title: text(v.title) }),
      vehicle_id: text(v.vehicle_id),
      external_company: text(v.external_company),
      external_plate: text(v.external_plate),
      driver_id: text(v.driver_id),
      driver2_id: text(v.driver2_id),
      depot_departure_at: fromLocalInput(v.depot_departure_at),
      staging_at: fromLocalInput(v.staging_at),
      departure_at: fromLocalInput(v.departure_at),
      depot_return_at: fromLocalInput(v.depot_return_at),
      passengers: text(v.passengers),
      boardings: this.boardingValues(),
      driver_note: text(v.driver_note),
      notes: text(v.notes),
      reason: text(v.reason),
      scope: this.scope(),
      base: o ? { vehicle_id: o.vehicle_id, external_company: o.external_company, driver_id: o.driver_id, driver2_id: o.driver2_id, date_from: o.date_from, date_to: o.date_to, depot_departure_at: o.depot_departure_at, depot_return_at: o.depot_return_at } : undefined,
    };
  }

  // ---------- Speichern, Ausgeben, Drucken ----------

  save() {
    this.formSubmitted.set(true);
    const timeErrors = this.timeErrors();
    if (Object.keys(timeErrors).length) {
      this.fieldErrors.set(timeErrors);
      this.notify(false, 'Bitte die markierten Zeiten mit Datum und Uhrzeit angeben.');
      return;
    }
    if (this.form.controls.title.value.trim() === '') {
      this.fieldErrors.set({ title: 'Bitte eine Bezeichnung angeben.' });
      this.notify(false, 'Bitte eine Bezeichnung angeben.');
      return;
    }
    // Nach dem Ausgeben braucht eine Änderung an Fahrzeug, Fahrern oder Terminen eine Begründung (der Server prüft es ebenfalls).
    if (((this.issued() && this.needsReason()) || this.matesIssued()) && this.form.controls.reason.value.trim() === '') {
      this.fieldErrors.set({ reason: 'Bitte eine Begründung für die Änderung angeben.' });
      this.notify(false, (this.issued() ? 'Der Fahrtauftrag' : 'Eine andere Strecke der Reise') + ' ist schon ausgegeben. Bitte eine Begründung für die Änderung angeben.');
      return;
    }
    const forAll = this.scope() === 'chain' && this.assignmentChanged();
    const count = this.chainCount();
    this.saving.set(true);
    this.api.update(this.id, this.toInput()).subscribe({
      next: (o) => {
        this.saving.set(false);
        this.formSubmitted.set(false);
        this.fieldErrors.set({});
        this.apply(o);
        this.notify(true, forAll ? `Gespeichert. Bus und Fahrer gelten für ${count} Strecken der Reise.` : 'Gespeichert.');
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Speichern fehlgeschlagen.', () => this.saving.set(false)),
    });
  }

  /** Beginn und Ende des Einsatzes sind Pflicht; die anderen Zeiten entweder ganz oder gar nicht. */
  private timeErrors(): Record<string, string> {
    const v = this.form.getRawValue();
    const wrong = MOMENTS.filter((k) => (k === 'depot_departure_at' || k === 'depot_return_at' || v[k] !== '') && !isCompleteMoment(v[k]));
    return Object.fromEntries(wrong.map((k) => [k, !momentParts(v[k]).date ? 'Bitte Datum und Uhrzeit angeben.' : 'Bitte auch die Uhrzeit angeben.']));
  }

  /** Die Zustiegsstellen wie der Server sie bekommt: getrimmt, ohne ganz leere Zeilen. */
  private boardingValues() {
    const t = (s: string | null | undefined) => (s ?? '').trim();
    return this.boardings.getRawValue()
      .map((b) => ({ kind: (b['kind'] === 'ausstieg' ? 'ausstieg' : 'zustieg') as TripOrderBoarding['kind'], place: t(b['place']), time: t(b['time']) || null, passengers: t(b['passengers']) || null }))
      .filter((b) => b.place !== '' || b.time !== null || b.passengers !== null);
  }

  private assignmentChanged(): boolean {
    const o = this.order();
    if (!o) return false;
    const was = this.toFormValue(o);
    const now = this.form.getRawValue();
    return (['vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id'] as const).some((k) => was[k] !== now[k].trim());
  }

  /** Hat sich etwas geändert, das nach dem Ausgeben eine Begründung braucht (nicht nur Hinweise und Notizen)? */
  needsReason(): boolean {
    const o = this.order();
    if (!o) return false;
    const was = this.toFormValue(o);
    const now = this.form.getRawValue();
    const fields = (['title', 'vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id', ...MOMENTS, 'passengers'] as const)
      .some((k) => String(was[k] ?? '') !== String(now[k] ?? ''));
    const savedBoardings = (o.boardings ?? []).map((b) => ({ kind: b.kind ?? 'zustieg', place: b.place, time: b.time || null, passengers: b.passengers || null }));
    return fields || JSON.stringify(savedBoardings) !== JSON.stringify(this.boardingValues());
  }

  async issue() {
    if (this.form.dirty) {
      this.notify(false, 'Bitte zuerst speichern, dann ausgeben.');
      return;
    }
    const o = this.order();
    if (!o) return;
    const ok = await this.confirm.ask({
      title: 'An Fahrer ausgeben',
      message: issueSummary(o),
      confirmLabel: 'Jetzt ausgeben',
      cancelLabel: 'Noch nicht',
    });
    if (!ok) return;
    this.issuing.set(true);
    this.api.issue(this.id).subscribe({
      next: (o) => {
        this.issuing.set(false);
        this.apply(o);
        this.notify(true, `Ausgegeben als ${o.number}. Jetzt kann die Fahrer-Fassung gedruckt werden.`);
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Das Ausgeben hat nicht geklappt.', () => this.issuing.set(false)),
    });
  }

  /** Zu früh ausgegeben: Begründung im Fenster, danach ist der Auftrag wieder frei änderbar. */
  async revoke() {
    const o = this.order();
    if (!o || this.form.dirty) return;
    const updated = await askReason(this.modals, {
      title: `Ausgabe zurücknehmen: ${o.number}`,
      message: 'Der Auftrag ist wieder frei änderbar und behält seine Nummer. Hat der Fahrer ihn schon, informieren Sie ihn bitte.',
      confirmLabel: 'Zurücknehmen',
      errorText: 'Die Ausgabe konnte nicht zurückgenommen werden.',
      save: (reason) => this.api.revoke(o.id, reason),
    });
    if (!updated) return;
    this.formSubmitted.set(false);
    this.fieldErrors.set({});
    this.apply(updated);
    this.notify(true, 'Ausgabe zurückgenommen. Der Fahrtauftrag lässt sich wieder ändern.');
  }

  /** Regelmäßige Fahrt streichen (mit Rückfrage) oder wieder aufnehmen. */
  async drop(dropped: boolean) {
    if (this.form.dirty) return;
    if (dropped) {
      const ok = await this.confirm.ask({
        title: 'Fahrt entfällt',
        message: 'Die Fahrt wird nicht disponiert und nicht berechnet. Hat der Fahrer den Auftrag schon, informieren Sie ihn bitte.',
        confirmLabel: 'Fahrt entfällt',
        cancelLabel: 'Abbrechen',
      });
      if (!ok) return;
    }
    this.api.drop(this.id, dropped).subscribe({
      next: () => this.load(),
      error: (e: HttpErrorResponse) => this.fail(e, 'Das hat nicht geklappt.', () => undefined),
    });
  }

  /** Druckvorschau der Fahrer-Fassung (ohne Preise). Zeigt den gespeicherten Stand, deshalb vorher speichern. */
  print() {
    const o = this.order();
    if (!o) return;
    if (this.form.dirty) {
      this.notify(false, 'Bitte zuerst speichern: Das PDF zeigt den gespeicherten Stand.');
      return;
    }
    this.printPreview.open({
      title: `Fahrtauftrag ${o.number ?? o.title}`,
      filename: `${o.number ?? 'Fahrtauftrag-Entwurf'}.pdf`,
      load: () => this.api.pdf(this.id),
    });
  }

  /** „Zurück“ oben. Nach ungespeicherten Änderungen fragt `canLeave`. */
  back() {
    void this.backNav.back('/fahrtauftraege');
  }

  canLeave = useFormPage({
    unsaved: () => !this.readOnly() && this.form.dirty,
    save: () => {
      if (!this.readOnly() && !this.saving() && !this.loading() && this.form.dirty) this.save();
    },
  });

  /** Was noch fehlt: vor dem Ausgeben Beginn und Ende, Fahrzeug und Fahrer 1, danach nur eine wieder entzogene Einteilung. */
  missingFields(): AssignmentField[] {
    const status = this.order()?.status;
    if (this.readOnly() || !status || status === 'erledigt') return [];
    const v = this.form.getRawValue();
    if (status === 'ausgegeben') return missingAssignment(v);
    const times = isCompleteMoment(v.depot_departure_at) && isCompleteMoment(v.depot_return_at) ? [] : ['times' as const];
    return [...times, ...(status === 'entwurf' ? missingAssignment(v) : [])];
  }

  /** Die eine Taste im Kasten „Nächster Schritt“ */
  nextAction(): NextAction | null {
    const o = this.order();
    if (!o) return null;
    return nextStepAction(o, { missing: this.missingFields(), dirty: this.form.dirty, canEdit: this.canEdit(), readOnly: this.readOnly() });
  }

  doNext(kind: NextAction['kind']) {
    if (kind === 'save') this.save();
    else if (kind === 'issue') void this.issue();
    else if (kind === 'print') this.print();
    else {
      const root = this.host.nativeElement;
      const field = kind === 'times'
        ? Array.from(root.querySelectorAll<HTMLInputElement>('#depot_departure_at_date, #depot_departure_at_time, #depot_return_at_date, #depot_return_at_time')).find((f) => !f.value)
        : root.querySelector<HTMLElement>(kind === 'vehicle' ? '#vehicle_id' : '#driver_id');
      field?.focus({ preventScroll: true });
      field?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  }

  /** Eingaben verwerfen, Formular auf den gespeicherten Stand zurücksetzen. */
  cancel() {
    const o = this.order();
    if (o) this.apply(o);
    this.formSubmitted.set(false);
    this.fieldErrors.set({});
    this.message.set(null);
  }

  private fail(e: HttpErrorResponse, fallback: string, done: () => void) {
    done();
    const errors: Record<string, string[]> = e.error?.errors ?? {};
    this.conflict.set(!!errors['conflict']);
    this.fieldErrors.set(Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v[0]])));
    this.notify(false, httpErrorText(e, fallback));
  }

  /** Meldung oben zeigen UND dorthin scrollen (die Tasten sitzen weit unten). Gescrollt wird am eigenen Host. */
  private notify(ok: boolean, text: string) {
    this.message.set({ ok, text });
    this.host.nativeElement.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
}
