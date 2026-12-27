import { CurrencyPipe, DatePipe } from '@angular/common';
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
import { AvailabilityResult, TripLeg, TripOrder, TripOrderBoarding, TripOrderInput, TripOrderService, statusBadge, tripStepLink } from '../../core/trip-order.service';
import { VehicleChoice, VehicleService } from '../../core/vehicle.service';
import { HelpLinkComponent } from '../../help/help-link.component';

import { askReason } from '../../shared/reason-modal.component';
import { Choice } from './assignment-choices';
import { AssignmentSelectComponent } from './assignment-select.component';
import { askSplit } from './split-legs-modal.component';
import { TripOrderStepsComponent } from './trip-order-steps.component';
import { NextAction, issueSummary, missingAssignment, nextStepAction } from './trip-order-steps';
import { fromLocalInput, toLocalInput } from './trip-order-time';

const KEY = 'fahrtauftraege';
const MOMENTS = ['starts_at', 'staging_at', 'departure_at', 'ends_at'] as const;
const ASSIGNMENT = ['title', 'vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id', 'passengers'] as const;
type LegForm = { id: string } & Record<(typeof MOMENTS)[number], string>;
type BoardingForm = { leg_id: string; kind: string; place: string; time: string; passengers: string };

/**
 * Fahrtauftrag nach dem Formular-Muster (docs/ClaudeCodePatterns/EditFormPattern.md), Drittelraster.
 * Ein Auftrag gilt für einen Bus und alle seine Strecken in der Reise: einmal Bus und Fahrer, darunter die Zeiten je Strecke. Hinweise des Servers zur
 * Zuweisung (Doppelbelegung, Fristen, Führerschein …) sind Warnungen, nie eine Sperre. Angelegt wird ein Fahrtauftrag hier nie:
 * Er entsteht mit der festgeschriebenen Auftragsbestätigung. Die Buchhaltung darf lesen und drucken, aber nicht ändern.
 */
@Component({
  selector: 'app-trip-order-form',
  imports: [CurrencyPipe, DatePipe, ReactiveFormsModule, RouterLink, HelpLinkComponent, TripOrderStepsComponent, EmptyDateDirective, AssignmentSelectComponent, MomentFieldComponent],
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

  form = this.fb.nonNullable.group({
    title: [''],
    vehicle_id: [''],
    external_company: [''],
    external_plate: [''],
    driver_id: [''],
    driver2_id: [''],
    passengers: [''],
    /** Je Strecke ihre Zeitpunkte "JJJJ-MM-TTTHH:MM" (MomentFieldComponent), auch halb ausgefüllt */
    legs: this.fb.array<FormGroup>([]),
    /** Zu- und Ausstiege aller Strecken in einer Liste */
    boardings: this.fb.array<FormGroup>([]),
    driver_note: [''],
    notes: [''],
    reason: [''],
  });

  get boardings(): FormArray<FormGroup> {
    return this.form.controls.boardings;
  }

  get legs(): FormArray<FormGroup> {
    return this.form.controls.legs;
  }

  private newBoarding(row?: BoardingForm): FormGroup {
    return this.fb.nonNullable.group(row ?? { leg_id: this.order()?.legs[0]?.id ?? '', kind: 'zustieg', place: '', time: '', passengers: '' });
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
    if (this.canEdit()) {
      this.vehicles.choices().subscribe((v) => this.vehicleChoices.set(v));
      this.drivers.choices().subscribe((d) => this.driverChoices.set(d));
    }
    if (this.canEdit()) this.followAvailability();
    // Auch der Wechsel zu einem anderen Auftrag desselben Busses bleibt auf dieser Seite
    this.route.paramMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((p) => {
      this.id = p.get('id') ?? '';
      this.memory.follow(KEY, this.id);
      this.message.set(null);
      this.load();
    });
  }

  /** Die Belegung folgt Abfahrt und Rückkehr schon während der Eingabe. */
  private followAvailability() {
    merge(this.form.valueChanges, this.applied).pipe(
      debounceTime(300),
      map(() => {
        const legs = this.legValues();
        const days = legs.flatMap((l) => [momentParts(l.starts_at).date, momentParts(l.ends_at).date]).filter(Boolean).sort();
        // Vor dem Laden oder ganz ohne Datum gibt es keinen Zeitraum zu prüfen
        if (!this.order() || this.readOnly() || !days.length) return null;
        return { from: days[0], to: days.at(-1)!, startsAt: fromLocalInput(legs[0].starts_at), endsAt: fromLocalInput(legs.at(-1)!.ends_at), except: this.id };
      }),
      distinctUntilChanged((a, b) => JSON.stringify(a) === JSON.stringify(b)),
      // Ohne Antwort fehlt nur der Hinweis in der Auswahl; nach dem Speichern prüft der Server ohnehin.
      switchMap((q) => (q ? this.api.availability(q).pipe(catchError(() => of(null))) : of(null))),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe((a) => this.availability.set(a));
  }

  /** Tag, an dem die Strecke beginnt, Vorgabe für ihre übrigen Zeiten */
  legDate(i: number): string {
    return momentParts(this.legValues()[i]?.starts_at ?? '').date;
  }

  private legValues(): LegForm[] {
    return this.legs.getRawValue() as LegForm[];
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
    this.form.reset(this.toFormValue(o), { emitEvent: false });
    // Strecken und Zustiege sind Listen: nach dem Zurücksetzen neu aufbauen
    this.legs.clear({ emitEvent: false });
    for (const l of o.legs) this.legs.push(this.fb.nonNullable.group(this.legForm(l)), { emitEvent: false });
    this.boardings.clear({ emitEvent: false });
    for (const b of this.savedBoardings(o)) this.boardings.push(this.newBoarding(b), { emitEvent: false });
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
      passengers: o.passengers ?? '',
      driver_note: o.driver_note ?? '',
      notes: o.notes ?? '',
      reason: '',
    };
  }

  /** Aus der Auftragsbestätigung sind oft nur die Tage bekannt: Dann fehlt nur noch die Uhrzeit. */
  private legForm(l: TripLeg): LegForm {
    return {
      id: l.id,
      starts_at: toLocalInput(l.starts_at) || (l.date_from ? `${l.date_from}T` : ''),
      staging_at: toLocalInput(l.staging_at),
      departure_at: toLocalInput(l.departure_at),
      ends_at: toLocalInput(l.ends_at) || (l.date_from ? `${l.date_to ?? l.date_from}T` : ''),
    };
  }

  private savedBoardings(o: TripOrder): BoardingForm[] {
    return o.legs.flatMap((l) => l.boardings.map((b) => ({ leg_id: l.id, kind: b.kind, place: b.place, time: b.time ?? '', passengers: b.passengers ?? '' })));
  }

  private toInput(): Partial<TripOrderInput> {
    const o = this.order();
    const v = this.form.getRawValue();
    const text = (s: string) => (s.trim() === '' ? null : s.trim());
    const boardings = this.boardingValues();
    return {
      ...(o?.unit_price ? {} : { title: text(v.title) }),
      vehicle_id: text(v.vehicle_id),
      external_company: text(v.external_company),
      external_plate: text(v.external_plate),
      driver_id: text(v.driver_id),
      driver2_id: text(v.driver2_id),
      passengers: text(v.passengers),
      legs: this.legValues().map((l) => ({
        id: l.id,
        starts_at: fromLocalInput(l.starts_at), staging_at: fromLocalInput(l.staging_at), departure_at: fromLocalInput(l.departure_at), ends_at: fromLocalInput(l.ends_at),
        boardings: boardings.filter((b) => b.leg_id === l.id).map(({ leg_id: _, ...b }) => b as TripOrderBoarding),
      })),
      driver_note: text(v.driver_note),
      notes: text(v.notes),
      reason: text(v.reason),
      base: o ? { vehicle_id: o.vehicle_id, external_company: o.external_company, driver_id: o.driver_id, driver2_id: o.driver2_id, date_from: o.date_from, date_to: o.date_to, starts_at: o.starts_at, ends_at: o.ends_at } : undefined,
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
    if (this.issued() && this.needsReason() && this.form.controls.reason.value.trim() === '') {
      this.fieldErrors.set({ reason: 'Bitte eine Begründung für die Änderung angeben.' });
      this.notify(false, 'Der Fahrtauftrag ist schon ausgegeben. Bitte eine Begründung für die Änderung angeben.');
      return;
    }
    this.saving.set(true);
    this.api.update(this.id, this.toInput()).subscribe({
      next: (o) => {
        this.saving.set(false);
        this.formSubmitted.set(false);
        this.fieldErrors.set({});
        this.apply(o);
        this.notify(true, o.missing_text ? `Gespeichert. ${o.missing_text}` : 'Gespeichert.');
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Speichern fehlgeschlagen.', () => this.saving.set(false)),
    });
  }

  /** Zeiten dürfen fehlen, solange geplant wird. Falsch ist nur eine halbe Eingabe; der vorgegebene Tag ohne Uhrzeit zählt nicht als Eingabe. */
  private timeErrors(): Record<string, string> {
    const saved = (this.order()?.legs ?? []).map((l) => this.legForm(l));
    return Object.fromEntries(this.legValues().flatMap((l, i) => MOMENTS
      .filter((k) => l[k] !== '' && !isCompleteMoment(l[k]) && l[k] !== saved[i]?.[k])
      .map((k) => [`legs.${i}.${k}`, momentParts(l[k]).date ? 'Bitte auch die Uhrzeit angeben.' : 'Bitte Datum und Uhrzeit angeben.'])));
  }

  /** Die Zu- und Ausstiege getrimmt, ohne ganz leere Zeilen */
  private boardingValues() {
    const t = (s: string) => s.trim();
    return (this.boardings.getRawValue() as BoardingForm[])
      .map((b) => ({ leg_id: b.leg_id, kind: b.kind, place: t(b.place), time: t(b.time) || null, passengers: t(b.passengers) || null }))
      .filter((b) => b.place !== '' || b.time !== null || b.passengers !== null);
  }

  /** Meldung des Servers zu einer Zeile der Zu- und Ausstiege */
  boardingError(): string | undefined {
    return Object.entries(this.fieldErrors()).find(([k]) => k.includes('.boardings'))?.[1];
  }

  /** Hat sich etwas geändert, das nach dem Ausgeben eine Begründung braucht (nicht nur Hinweise und Notizen)? */
  needsReason(): boolean {
    const o = this.order();
    if (!o) return false;
    const was = this.toFormValue(o);
    const now = this.form.getRawValue();
    const boardings = this.savedBoardings(o).map((b) => ({ ...b, time: b.time || null, passengers: b.passengers || null }));
    return ASSIGNMENT.some((k) => was[k] !== now[k])
      || JSON.stringify(o.legs.map((l) => this.legForm(l))) !== JSON.stringify(this.legValues())
      || JSON.stringify(boardings) !== JSON.stringify(this.boardingValues());
  }

  // ---------- Strecken abtrennen ----------

  /** Aufteilen und Zusammenlegen geht nur, solange kein Fahrer den Auftrag hat. */
  canSplit = computed(() => !this.readOnly() && !this.issued() && !!this.order()?.journey_id);

  canMerge = computed(() => this.canSplit() && (this.order()?.siblings ?? []).every((s) => !s.issued && !s.number));

  async split() {
    const o = this.order();
    if (!o || this.form.dirty) return;
    const created = await askSplit(this.modals, o);
    if (!created) return;
    this.notify(true, `Abgetrennt: „${created.title}“ ist jetzt ein eigener Fahrtauftrag. Sie finden ihn rechts unter „Derselbe Bus in dieser Reise“.`);
    this.load();
  }

  async merge() {
    const o = this.order();
    if (!o || this.form.dirty) return;
    const ok = await this.confirm.ask({
      title: 'Wieder zusammenlegen',
      message: 'Alle Strecken dieses Busses stehen danach in diesem Fahrtauftrag. Bus und Fahrer von hier gelten für alle. Der Bus bleibt zwischen den Strecken am Ziel.',
      confirmLabel: 'Zusammenlegen',
    });
    if (!ok) return;
    this.api.merge(this.id).subscribe({
      next: (r) => {
        this.apply(r);
        this.notify(true, 'Zusammengelegt.' + (r.missing_text ? ` ${r.missing_text}` : ''));
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Das Zusammenlegen hat nicht geklappt.', () => undefined),
    });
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

  /** Was für „Geplant“ noch fehlt, schon während der Eingabe: diese Felder sind markiert. */
  missing() {
    if (this.readOnly()) return { vehicle: false, driver: false };
    return missingAssignment(this.form.getRawValue());
  }

  /** Die eine Taste im Kasten „Nächster Schritt“ */
  nextAction(): NextAction | null {
    const o = this.order();
    return o ? nextStepAction(o, { dirty: this.form.dirty, readOnly: this.readOnly() }) : null;
  }

  doNext(kind: NextAction['kind']) {
    const o = this.order()!;
    if (kind === 'save') this.save();
    else if (kind === 'issue') void this.issue();
    else if (kind === 'print') this.print();
    else if (kind === 'report' || kind === 'open') void this.router.navigate(tripStepLink(o), { fragment: o.next_step?.step === 'zahlung' ? 'zahlungen' : undefined });
    else {
      const root = this.host.nativeElement;
      const m = this.missing();
      const field = m.vehicle ? root.querySelector<HTMLElement>('#vehicle_id') : m.driver ? root.querySelector<HTMLElement>('#driver_id')
        : (Array.from(root.querySelectorAll<HTMLInputElement>('.leg-start input, .leg-end input')).find((f) => !f.value) ?? root.querySelector<HTMLElement>('#vehicle_id'));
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
