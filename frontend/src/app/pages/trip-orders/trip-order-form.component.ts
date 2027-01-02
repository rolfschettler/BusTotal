import { CurrencyPipe, DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, ElementRef, OnInit, computed, inject, signal } from '@angular/core';
import { takeUntilDestroyed } from '@angular/core/rxjs-interop';
import { FormArray, FormBuilder, FormGroup, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { CustomerLineComponent } from '../../shared/customer-line.component';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { EmptyDateDirective } from '../../shared/empty-date.directive';
import { momentParts } from '../../shared/moment-field.component';
import { NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { catchError, debounceTime, distinctUntilChanged, map, merge, of, Subject, switchMap, tap } from 'rxjs';
import { BackNavigation } from '../../core/back-navigation.service';
import { AuthService } from '../../core/auth.service';
import { ConfirmService } from '../../core/confirm.service';
import { DocumentService } from '../../core/document.service';
import { Depot, DepotService } from '../../core/depot.service';
import { DriverChoice, DriverService } from '../../core/driver.service';
import { useFormPage } from '../../core/form-page';
import { httpErrorText } from '../../core/http-error';
import { ListMemory } from '../../core/list-memory.service';
import { MailModalComponent } from '../../shared/mail-modal.component';
import { SentMailsComponent } from '../../shared/sent-mails.component';
import { PrintPreviewService } from '../../core/print-preview.service';
import { AvailabilityResult, CreatedTrip, TripOrder, TripOrderBoarding, TripOrderInput, TripOrderService, statusBadge, tripStepLink, tripStepQuery } from '../../core/trip-order.service';
import { VehicleChoice, VehicleService } from '../../core/vehicle.service';
import { HelpLinkComponent } from '../../help/help-link.component';

import { isOver } from '../journeys/journey-step';
import { Choice } from './assignment-choices';
import { AssignmentSelectComponent } from './assignment-select.component';
import { TripOrderStepsComponent } from './trip-order-steps.component';
import { NextAction, issueSummary, issuedChange, missingAssignment, nextStepAction, sendLabel } from './trip-order-steps';
import { LegForm, LegMoments, endError, legForm, legInput, legMoments, otherDay } from './leg-times';
import { fromLocalInput, toLocalInput } from './trip-order-time';

const KEY = 'fahrtauftraege';
const ASSIGNMENT = ['title', 'vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id', 'passengers', 'depot_place'] as const;
type BoardingForm = { leg_id: string; kind: string; place: string; time: string; passengers: string };

/**
 * Fahrtauftrag nach dem Formular-Muster (docs/ClaudeCodePatterns/EditFormPattern.md), Drittelraster.
 * Ein Auftrag gilt für einen Bus und alle seine Strecken in der Reise: oben je Strecke Ziel und Termine (die Eckdaten), darunter die Einteilung der Dispo. Hinweise des Servers zur
 * Zuweisung (Doppelbelegung, Fristen, Führerschein …) sind Warnungen, nie eine Sperre. Angelegt wird ein Fahrtauftrag hier nie:
 * Er entsteht mit der festgeschriebenen Auftragsbestätigung. Die Buchhaltung darf lesen und drucken, aber nicht ändern.
 */
@Component({
  selector: 'app-trip-order-form',
  imports: [FormErrorsDirective, CurrencyPipe, DatePipe, ReactiveFormsModule, RouterLink, HelpLinkComponent, TripOrderStepsComponent, EmptyDateDirective, AssignmentSelectComponent, SentMailsComponent, CustomerLineComponent],
  templateUrl: './trip-order-form.component.html',
  host: { class: 'form-page form-page-record' },
})
export class TripOrderFormComponent implements OnInit {
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private api = inject(TripOrderService);
  private documents = inject(DocumentService);
  invoicing = signal(false);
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

  private depotApi = inject(DepotService);
  /** Zur Auswahl im Feld „Betriebshof“ */
  depots = signal<Depot[]>([]);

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
  /** Kommt man von „Neue Fahrt“: was gerade entstanden ist. Nur an dem Auftrag, der sich dabei geöffnet hat. */
  private fresh = (this.router.getCurrentNavigation()?.extras.state?.['created'] as CreatedTrip | undefined) ?? null;
  created = signal<CreatedTrip | null>(null);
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
    depot_place: [''],
    contact_name: [''],
    contact_phone: [''],
    /** Je Strecke Ziel, Von, Bis und die Uhrzeiten (LegForm) */
    legs: this.fb.array<FormGroup>([]),
    /** Zu- und Ausstiege aller Strecken in einer Liste */
    boardings: this.fb.array<FormGroup>([]),
    driver_note: [''],
    notes: [''],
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
      // Ohne Antwort fehlen nur die Vorschläge, das Feld lässt sich trotzdem ausfüllen
      this.depotApi.list().pipe(catchError(() => of([]))).subscribe((d) => this.depots.set(d));
    }
    if (this.canEdit()) this.followAvailability();
    // Auch der Wechsel zu einem anderen Auftrag desselben Busses bleibt auf dieser Seite
    this.route.paramMap.pipe(takeUntilDestroyed(this.destroyRef)).subscribe((p) => {
      this.id = p.get('id') ?? '';
      this.memory.follow(KEY, this.id);
      this.message.set(null);
      this.created.set(this.fresh?.trip_order_ids[0] === this.id ? this.fresh : null);
      this.fresh = null;
      this.load();
    });
  }

  /** Die Belegung folgt Abfahrt und Rückkehr schon während der Eingabe. */
  private followAvailability() {
    merge(this.form.valueChanges, this.applied).pipe(
      debounceTime(300),
      map(() => {
        const legs = this.legValues();
        // Vor dem Laden oder ganz ohne Datum gibt es keinen Zeitraum zu prüfen
        if (!this.order() || this.readOnly()) return null;
        const moments = legs.map((_, i) => this.moments(i));
        const days = legs.flatMap((l, i) => [l.from, l.to, momentParts(moments[i].ends_at).date]).filter(Boolean).sort();
        if (!days.length) return null;
        return { from: days[0], to: days.at(-1)!, startsAt: fromLocalInput(moments[0].starts_at), endsAt: fromLocalInput(moments.at(-1)!.ends_at), except: this.id };
      }),
      distinctUntilChanged((a, b) => JSON.stringify(a) === JSON.stringify(b)),
      // Ohne Antwort fehlt nur der Hinweis in der Auswahl; nach dem Speichern prüft der Server ohnehin.
      switchMap((q) => (q ? this.api.availability(q).pipe(catchError(() => of(null))) : of(null))),
      takeUntilDestroyed(this.destroyRef),
    ).subscribe((a) => this.availability.set(a));
  }

  /** Die Zeitpunkte der Strecke, wie sie aus Tagen und Uhrzeiten entstehen */
  private moments(i: number): LegMoments {
    return legMoments(this.legValues()[i], this.order()!.legs[i]);
  }

  /** „am 11.05.2027“, wenn eine Uhrzeit nicht am Von-Tag (das Ende: nicht am Bis-Tag) liegt */
  dayNote(i: number, key: keyof LegMoments): string {
    const l = this.legValues()[i];
    return otherDay(this.moments(i)[key], key === 'ends_at' || key === 'return_at' || key === 'return_arrival_at' ? l.to || l.from : l.from);
  }

  /** Die Zeit nach der geplanten Strecke. Sie gehört zu den gespeicherten Uhrzeiten und verschwindet, sobald man eine ändert. */
  routeTime(i: number, key: keyof LegMoments): { text: string; short: boolean } | null {
    const t = this.order()?.legs[i]?.route_times?.[key];
    if (!t || this.legs.at(i).dirty) return null;
    const at = momentParts(toLocalInput(t.at));
    // Weicht die Uhrzeit nur um Rundungsminuten ab, sähe der Hinweis wie ein Widerspruch aus
    const entered = this.moments(i)[key];
    if (t.state !== 'zu_knapp' && entered && Math.abs(new Date(entered).getTime() - new Date(t.at).getTime()) <= 10 * 60_000) return null;
    const day = at.date === momentParts(this.moments(i)[key]).date ? '' : `am ${at.date.split('-').reverse().join('.')} `;
    return t.state === 'zu_knapp'
      ? { short: true, text: `Zu knapp: nach der Strecke frühestens ${day}${at.time} Uhr.` }
      : { short: false, text: `Nach der Strecke etwa ${day}${at.time} Uhr.` };
  }

  /** Startet oder endet dieser Auftrag am Betriebshof? */
  usesDepot = computed(() => !!this.order()?.legs.some((l) => l.from_depot || l.to_depot));

  /** Bis folgt Von, wenn es leer ist oder davor läge */
  fromChanged(i: number) {
    const { from, to } = this.legValues()[i];
    if (from && (!to || to < from)) this.legs.at(i).patchValue({ to: from });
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
    for (const l of o.legs) this.legs.push(this.fb.nonNullable.group(legForm(l)), { emitEvent: false });
    this.boardings.clear({ emitEvent: false });
    for (const b of this.savedBoardings(o)) this.boardings.push(this.newBoarding(b), { emitEvent: false });
    this.form.markAsPristine();
    if (this.readOnly()) this.form.disable({ emitEvent: false });
    else {
      this.form.enable({ emitEvent: false });
      // Festpreis: Ort und Ziel sind mit dem Kunden vereinbart
      o.legs.forEach((l, i) => {
        if (l.agreed) for (const name of ['pickup', 'destination']) this.legs.at(i).get(name)!.disable({ emitEvent: false });
      });
    }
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
      depot_place: o.depot_place ?? '',
      contact_name: o.contact_name ?? '',
      contact_phone: o.contact_phone ?? '',
      driver_note: o.driver_note ?? '',
      notes: o.notes ?? '',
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
      depot_place: text(v.depot_place),
      contact_name: text(v.contact_name),
      contact_phone: text(v.contact_phone),
      legs: this.legValues().map((l, i) => ({
        ...legInput(l, this.order()!.legs[i]),
        boardings: boardings.filter((b) => b.leg_id === l.id).map(({ leg_id: _, ...b }) => b as TripOrderBoarding),
      })),
      driver_note: text(v.driver_note),
      notes: text(v.notes),
      base: o ? { vehicle_id: o.vehicle_id, external_company: o.external_company, driver_id: o.driver_id, driver2_id: o.driver2_id, date_from: o.date_from, date_to: o.date_to, starts_at: o.starts_at, ends_at: o.ends_at } : undefined,
    };
  }

  // ---------- Speichern, Ausgeben, Drucken ----------

  save() {
    this.formSubmitted.set(true);
    const errors = { ...(this.form.controls.title.value.trim() ? {} : { title: 'Bitte eine Bezeichnung angeben.' }), ...this.legErrors() };
    if (Object.keys(errors).length) {
      this.fieldErrors.set(errors);
      const early = this.legValues().map((_, i) => endError(this.moments(i))).find(Boolean);
      this.notify(false, 'Nicht gespeichert. ' + (early || 'Bitte die rot markierten Felder ausfüllen.'));
      return;
    }
    // Alles stimmt: Die Meldung vom vorigen Versuch verschwindet
    this.message.set(null);
    this.fieldErrors.set({});
    void this.storeAsked();
  }

  /** Hat der Fahrer einen betroffenen Auftrag schon, weist ein Fenster darauf hin. Es fragt nichts ab. */
  private async storeAsked() {
    // Strg+S bei offenem Fenster öffnet kein zweites
    if (this.modals.hasOpenModals()) return;
    const stay = this.changesCrew() ? this.order()?.stay : null;
    if (stay?.issued.length || (this.issued() && this.changesTrip())) {
      const ok = await this.confirm.ask({ ...issuedChange(stay?.issued ?? []), confirmLabel: 'Speichern', enterConfirms: true });
      if (!ok) return;
    }
    this.store(stay?.count ?? 1);
  }

  private changesCrew(): boolean {
    const o = this.order();
    if (!o) return false;
    const [was, now] = [this.toFormValue(o), this.form.getRawValue()];
    return (['vehicle_id', 'external_company', 'external_plate', 'driver_id', 'driver2_id'] as const).some((k) => was[k] !== now[k].trim());
  }

  private store(trips: number) {
    this.saving.set(true);
    this.api.update(this.id, this.toInput()).subscribe({
      next: (o) => this.stored(o, trips),
      error: (e: HttpErrorResponse) => this.fail(e, 'Speichern fehlgeschlagen.', () => this.saving.set(false)),
    });
  }

  private stored(o: TripOrder, trips: number) {
    this.saving.set(false);
    this.formSubmitted.set(false);
    this.fieldErrors.set({});
    this.apply(o);
    // Was als Nächstes fehlt, steht schon im Kasten „Nächster Schritt“
    this.notify(true, trips > 1 ? `Gespeichert. Bus und Fahrer gelten jetzt für ${trips === 2 ? 'beide' : `alle ${trips}`} Fahrten.` : 'Gespeichert.');
  }

  /** Pflicht sind nur die Eckdaten (Felder mit Stern): Ziel, Tage, Abfahrt und Ende. Bus und Fahrer dürfen offen bleiben, das ist Aufgabe der Dispo. */
  private legErrors(): Record<string, string> {
    return Object.fromEntries(this.legValues().flatMap((l, i) => {
      const errors: [string, string][] = [];
      if (!l.destination.trim()) errors.push(['destination', 'Bitte das Ziel angeben.']);
      if (!l.from) errors.push(['date_from', 'Bitte den ersten Tag angeben.']);
      if (!l.to) errors.push(['date_to', 'Bitte den letzten Tag angeben.']);
      else if (l.to < l.from) errors.push(['date_to', 'Die Rückkehr liegt vor der Abfahrt.']);
      if (!l.start) errors.push(['starts_at', 'Bitte die Uhrzeit angeben.']);
      if (!l.end) errors.push(['ends_at', 'Bitte die Uhrzeit angeben.']);
      else if (endError(this.moments(i))) errors.push(['ends_at', 'Bitte später eintragen.']);
      return errors.map(([k, text]) => [`legs.${i}.${k}`, text]);
    }));
  }

  /** Die Zu- und Ausstiege getrimmt, ohne ganz leere Zeilen */
  private boardingValues() {
    const t = (s: string) => s.trim();
    return (this.boardings.getRawValue() as BoardingForm[])
      .map((b) => ({ leg_id: b.leg_id, kind: b.kind, place: t(b.place), time: t(b.time) || null, passengers: t(b.passengers) || null }))
      .filter((b) => b.place !== '' || b.time !== null || b.passengers !== null);
  }

  /** Name der Zeile beim Server, "legs.0.boardings.1.": gezählt je Strecke und ohne leere Zeilen, wie in boardingValues() */
  boardingKey(i: number): string {
    const rows = this.boardings.getRawValue() as BoardingForm[];
    const leg = rows[i].leg_id;
    const before = rows.slice(0, i).filter((b) => b.leg_id === leg && (b.place.trim() || b.time || b.passengers.trim())).length;
    return `legs.${this.order()?.legs.findIndex((l) => l.id === leg) ?? 0}.boardings.${before}.`;
  }

  /** Hat sich etwas an der Fahrt geändert (nicht nur Ansprechpartner, Hinweise und Notizen)? */
  private changesTrip(): boolean {
    const o = this.order();
    if (!o) return false;
    const was = this.toFormValue(o);
    const now = this.form.getRawValue();
    const boardings = this.savedBoardings(o).map((b) => ({ ...b, time: b.time || null, passengers: b.passengers || null }));
    return ASSIGNMENT.some((k) => was[k] !== now[k])
      || JSON.stringify(o.legs.map((l) => legForm(l))) !== JSON.stringify(this.legValues())
      || JSON.stringify(boardings) !== JSON.stringify(this.boardingValues());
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
        this.notify(true, `Ausgegeben als ${o.number}. Senden Sie den Auftrag jetzt oben rechts per E-Mail oder drucken Sie ihn.`);
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Das Ausgeben hat nicht geklappt.', () => this.issuing.set(false)),
    });
  }

  /** Zu früh ausgegeben: Rückfrage mit den Folgen, danach ist der Auftrag wieder frei änderbar. */
  async revoke() {
    const o = this.order();
    if (!o || this.form.dirty) return;
    const ok = await this.confirm.ask({
      title: `Ausgabe zurücknehmen: ${o.number}`,
      message: 'Der Auftrag ist wieder frei änderbar und behält seine Nummer. Hat der Fahrer ihn schon, informieren Sie ihn bitte.',
      confirmLabel: 'Zurücknehmen',
      enterConfirms: true,
    });
    if (!ok) return;
    this.api.revoke(o.id).subscribe({
      next: (updated) => {
        this.formSubmitted.set(false);
        this.fieldErrors.set({});
        this.apply(updated);
        this.notify(true, 'Ausgabe zurückgenommen. Der Fahrtauftrag lässt sich wieder ändern.');
      },
      error: (e: HttpErrorResponse) => this.fail(e, 'Die Ausgabe konnte nicht zurückgenommen werden.', () => undefined),
    });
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
      // Mit dem neuen Ausdruck gilt „geändert“ im Server als erledigt
      load: () => this.api.pdf(this.id).pipe(tap(() => o.changed_at && !this.form.dirty && this.load())),
    });
  }

  readonly sendLabel = sendLabel;

  /** Per E-Mail an Fahrer oder Fremdunternehmer. Danach gilt „Fahrer informieren“ im Server als erledigt. */
  async sendMail() {
    const o = this.order();
    if (!o) return;
    if (this.form.dirty) {
      this.notify(false, 'Bitte zuerst speichern: Verschickt wird der gespeicherte Stand.');
      return;
    }
    const r = await MailModalComponent.ask(this.modals, { kind: 'trip-orders', id: o.id }, `Fahrtauftrag ${o.number}`);
    if (!r || this.id !== o.id) return;
    this.load();
    this.notify(true, r.text);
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

  /** Was noch einzuteilen ist, schon während der Eingabe: Gelb markiert, denn ein Eintrag ist wahrscheinlich sinnvoll, aber keine Pflicht. */
  missing() {
    if (this.readOnly()) return { vehicle: false, driver: false };
    return missingAssignment(this.form.getRawValue());
  }

  /** Die eine Taste im Kasten „Nächster Schritt“ */
  /** Nach der Fahrt gibt es nichts mehr auszugeben oder zurückzunehmen */
  over = computed(() => {
    const o = this.order();
    return !!o && isOver(o);
  });

  /** „ für beide Busse“, damit klar ist, warum die Rechnung auch bei den anderen Bussen steht; leer bei einem Bus */
  invoiceFor(o: TripOrder): string {
    const n = o.invoice_buses ?? 1;
    return n < 2 ? '' : n === 2 ? ' für beide Busse' : ` für alle ${n} Busse`;
  }

  nextAction(): NextAction | null {
    const o = this.order();
    return o ? nextStepAction(o, { dirty: this.form.dirty, readOnly: this.readOnly() }) : null;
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
        this.message.set({ ok: false, text: httpErrorText(e, 'Die Rechnung konnte nicht erstellt werden.') });
      },
    });
  }

  doNext(kind: NextAction['kind']) {
    const o = this.order()!;
    if (kind === 'save') this.save();
    else if (kind === 'issue') void this.issue();
    else if (kind === 'send') void this.sendMail();
    // Auch während der Fahrt (Schritt „abwarten“) führt die Taste ins Erfassungsblatt
    else if (kind === 'report') void this.router.navigate(['/fahrtauftraege', o.id, 'rueckerfassung']);
    else if (kind === 'open' && o.next_step?.create_from) this.createInvoice(o.next_step.create_from);
    else if (kind === 'open') void this.router.navigate(tripStepLink(o), { queryParams: tripStepQuery(o), fragment: o.next_step?.step === 'zahlung' ? 'zahlungen' : undefined });
    else {
      const root = this.host.nativeElement;
      const m = this.missing();
      // Erst die Eckdaten, dann die Einteilung
      const field = Array.from(root.querySelectorAll<HTMLInputElement>('.leg-fact input')).find((f) => !f.value.trim())
        ?? root.querySelector<HTMLElement>(m.driver && !m.vehicle ? '#driver_id' : '#vehicle_id');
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
