import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, DestroyRef, ElementRef, Injector, NgZone, OnInit, ViewEncapsulation, afterNextRender, computed, inject, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule } from '@angular/forms';
import { ActivatedRoute, RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { ConfirmService } from '../../core/confirm.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { ListMemory } from '../../core/list-memory.service';
import { AvailabilityResult, Board, BoardResource, BoardTrip, TripOrderService } from '../../core/trip-order.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { issuedChange } from '../trip-orders/trip-order-steps';
import { Choice } from '../trip-orders/assignment-choices';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { MomentFieldComponent, isCompleteMoment, momentParts } from '../../shared/moment-field.component';
import { fromLocalInput } from '../trip-orders/trip-order-time';
import { AssignmentSelectComponent } from '../trip-orders/assignment-select.component';
import { AssignmentChange, BarHours, BoardBar, BoardMode, BoardRow, BoardView, RowConflict, addDays, barPartners, barState, boardDays, boardRows, canAddDriver2, clashRows, daySpan, dropChange, hasAnyClash, hasClash, isDayBoard, legsOfDay, missingText, monthEnd, monthStart, openTrips, periodText, rowConflicts, standingParts, today, touchesHour, tripHours, undatedTrips, withoutDriver2 } from './board';

const KEY = 'plantafel';
type BoardParams = { from: string; view: BoardView; mode: BoardMode };

/**
 * Plantafel: links was noch einzuteilen ist, in der Mitte je Bus oder Fahrer eine Zeile über einen Monat oder über einen Tag mit Uhrzeiten, rechts die Einteilung der
 * gewählten Fahrt. Eingeteilt wird durch Ziehen auf eine Zeile oder im Feld rechts (auch ohne Maus). Das Datum bleibt fest: Es gehört
 * zum Auftrag des Kunden. Ein Eintrag ist ein Fahrtauftrag: ein Bus mit allen seinen Strecken der Reise. Die Buchhaltung sieht nur die Busse.
 */
@Component({
  selector: 'app-dispatch-board',
  imports: [FormErrorsDirective, DatePipe, ReactiveFormsModule, RouterLink, HelpLinkComponent, AssignmentSelectComponent, MomentFieldComponent],
  templateUrl: './dispatch-board.component.html',
  // Gemeinsame Gestaltung, aber nur mit dieser Seite geladen (hält das Startpaket klein)
  styleUrl: '../../../styles/_board.scss',
  encapsulation: ViewEncapsulation.None,
  host: { class: 'list-page' },
})
export class DispatchBoardComponent implements OnInit {
  private api = inject(TripOrderService);
  private route = inject(ActivatedRoute);
  private auth = inject(AuthService);
  private confirm = inject(ConfirmService);
  private memory = inject(ListMemory);
  private fb = inject(FormBuilder);
  private zone = inject(NgZone);
  private destroyRef = inject(DestroyRef);
  private injector = inject(Injector);
  private host = inject<ElementRef<HTMLElement>>(ElementRef);

  canEdit = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  mode = signal<BoardMode>('month');
  from = signal(monthStart(today()));
  view = signal<BoardView>('vehicles');
  board = signal<Board | null>(null);
  loading = signal(false);
  error = signal<string | null>(null);
  /** Fehler je Feld im Bereich rechts, am Feld rot */
  fieldErrors = signal<Record<string, string>>({});

  readonly today = today();
  readonly state = barState;
  readonly missing = missingText;
  readonly period = periodText;
  readonly clash = hasClash;
  readonly anyClash = hasAnyClash;
  readonly conflicts = rowConflicts;
  private shownConflict = { key: '', index: 0 };
  /** Gezeichnet wird, was geladen ist: Beim Umschalten bleibt die alte Tafel stehen, bis die neue da ist. */
  dayView = computed(() => (this.board() ? isDayBoard(this.board()!) : this.mode() === 'day'));
  readonly hours = Array.from({ length: 24 }, (_, h) => h);
  private now = signal(new Date());
  /** Der Strich für die aktuelle Uhrzeit, in Prozent des Tages; null, wenn ein anderer Tag zu sehen ist */
  nowLine = computed(() => {
    const now = this.now();
    return this.dayView() && this.board()?.from === today(now) ? ((now.getHours() * 60 + now.getMinutes()) / 1440) * 100 : null;
  });
  days = computed(() => boardDays(this.board()?.from ?? this.from(), this.board()?.to ?? this.from()));
  rows = computed(() => (this.board() ? boardRows(this.board()!, this.view()) : []));
  /** Busse und Fahrer mit Terminkonflikt: steht am Umschalter, damit man auch den in der anderen Ansicht findet */
  clashes = computed(() => ({ vehicles: this.board() ? clashRows(this.board()!, 'vehicles') : 0, drivers: this.board() ? clashRows(this.board()!, 'drivers') : 0 }));
  open = computed(() => (this.board() ? openTrips(this.board()!) : []));

  /** Nur in der Ansicht „Fahrer 2“ gezeigt: ein Angebot, kein Rückstand */
  single = computed(() => (this.board() ? withoutDriver2(this.board()!) : []));
  undated = computed(() => (this.board() ? undatedTrips(this.board()!) : []));

  hint = computed(() => ({
    vehicles: 'Ziehen Sie eine Fahrt auf einen Bus oder klicken Sie sie an.',
    drivers: 'Ziehen Sie eine Fahrt auf einen Fahrer oder klicken Sie sie an.',
    drivers2: 'Ziehen Sie eine Fahrt auf einen Fahrer: Er wird Fahrer 2.',
  })[this.view()]);

  // ---------- Gewählte Fahrt ----------
  selectedId = signal<string | null>(null);
  selected = computed(() => this.board()?.trips.find((t) => t.id === this.selectedId()) ?? null);
  availability = signal<AvailabilityResult | null>(null);
  form = this.fb.nonNullable.group({ vehicle_id: [''], driver_id: [''], driver2_id: [''], starts_at: [''], ends_at: [''] });
  saving = signal(false);
  saved = signal(false);
  /** Für so viele Fahrten galt die letzte Änderung (der Bus bleibt am Ziel) */
  savedTrips = signal(1);
  panelError = signal<string | null>(null);
  editable = computed(() => this.canEdit() && !!this.selected() && !this.selected()!.locked);

  vehicleOptions = computed(() => this.options(this.board()?.vehicles));
  driverOptions = computed(() => this.options(this.board()?.drivers));

  // ---------- Ziehen ----------
  drag = signal<{ trip: BoardTrip; from: string | null } | null>(null);
  dragAvailability = signal<AvailabilityResult | null>(null);
  over = signal<string | null>(null);
  /** Die Tage der gezogenen Fahrt. Das Datum bleibt fest, egal über welcher Spalte die Maus steht: Die Vorschau zeigt es dort. */
  dragDays = computed(() => {
    const t = this.drag()?.trip;
    return t?.date_from && this.board() ? daySpan(this.board()!, t.date_from, t.date_to ?? t.date_from) : null;
  });

  /** Dieselbe Vorschau in der Tagesansicht: an der Uhrzeit der Fahrt */
  dragHours = computed(() => {
    const t = this.drag()?.trip;
    return t && this.board() && this.dayView() ? tripHours(this.board()!.from, t) : null;
  });

  private requestNo = 0;
  /** Wohin die Monatstafel nach dem nächsten Laden rollt: ein Tag, `auto` (gewählte Fahrt, sonst heute) oder null (bleibt stehen) */
  private reveal: string | null = 'auto';

  ngOnInit() {
    const saved = this.memory.params<BoardParams>(KEY);
    if (saved) {
      this.from.set(saved.from);
      this.view.set(saved.view);
      this.mode.set(saved.mode);
    }
    this.selectedId.set(this.memory.current(KEY));
    // Aus dem Fahrtauftrag („Auf der Plantafel disponieren“): diese Fahrt an ihrem Tag
    const { fahrt, tag } = this.route.snapshot.queryParams;
    if (fahrt) {
      if (tag) this.from.set(this.firstDay(tag));
      this.selectedId.set(fahrt);
      this.memory.select(KEY, fahrt);
    }
    this.load();
    // Außerhalb der Zone, sonst gilt die Seite nie als fertig geladen
    const timer = this.zone.runOutsideAngular(() => setInterval(() => this.now.set(new Date()), 60_000));
    this.destroyRef.onDestroy(() => clearInterval(timer));
  }

  canLeave = useFormPage({ unsaved: () => this.form.dirty, save: () => this.save() });

  private options(list: BoardResource[] | null | undefined): Choice[] {
    return (list ?? []).filter((r) => !r.archived).map((r) => ({ id: r.id, label: r.detail ? `${r.name} · ${r.detail}` : r.name }));
  }

  current(id: string | null, name: string | null): Choice | null {
    return id && name ? { id, label: name } : null;
  }

  // ---------- Zeitraum und Ansicht ----------

  async showFrom(day: string, reveal = day) {
    if (!day || !(await this.settled())) return;
    this.close();
    this.from.set(this.firstDay(day));
    this.reveal = reveal;
    this.load();
  }

  /** Erster Tag der Tafel, auf der dieser Tag zu sehen ist */
  private firstDay(day: string): string {
    return this.mode() === 'day' ? day : monthStart(day);
  }

  move(direction: 1 | -1) {
    void this.showFrom(this.mode() === 'day' ? addDays(this.from(), direction) : monthStart(this.from(), direction), 'auto');
  }

  /** Umschalten zwischen Tag und Monat. Die gewählte Fahrt bleibt gewählt, wenn sie auch dort zu sehen ist. */
  async showMode(mode: BoardMode, day?: string) {
    if (mode === this.mode() || !(await this.settled())) return;
    const target = day ?? (mode === 'day' ? this.likelyDay() : this.from());
    this.mode.set(mode);
    this.from.set(this.firstDay(target));
    // Zurück in den Monat: Der eben gezeigte Tag bleibt im Bild
    this.reveal = target;
    this.load();
  }

  /** Welcher Tag ist gemeint? Der der gewählten Fahrt, sonst heute, sonst der erste der Tafel. */
  private likelyDay(): string {
    const first = this.from();
    const last = monthEnd(first);
    const trip = this.selected()?.date_from;
    if (trip && trip <= last) return trip < first ? first : trip;
    const now = today();
    return now >= first && now <= last ? now : first;
  }

  showView(view: BoardView) {
    this.view.set(view);
    this.remember();
  }

  private remember() {
    this.memory.saveParams(KEY, { from: this.from(), view: this.view(), mode: this.mode() } satisfies BoardParams);
  }

  load() {
    this.loading.set(true);
    this.error.set(null);
    const request = ++this.requestNo;
    this.api.board(this.from(), this.mode() === 'day' ? 1 : boardDays(this.from(), monthEnd(this.from())).length).subscribe({
      next: (b) => {
        if (request !== this.requestNo) return;
        this.loading.set(false);
        this.board.set(b);
        if (!b.drivers) this.view.set('vehicles');
        this.remember();
        if (this.selected()) {
          // Eine angefangene Auswahl bleibt beim Aktualisieren stehen
          if (!this.form.dirty) this.fill();
          this.loadAvailability();
        } else this.close();
        this.revealAfterLoad(b);
      },
      error: (e: HttpErrorResponse) => {
        if (request !== this.requestNo) return;
        this.loading.set(false);
        this.error.set(httpErrorText(e, 'Die Plantafel konnte nicht geladen werden.'));
      },
    });
  }

  private revealAfterLoad(b: Board) {
    const wanted = this.reveal;
    this.reveal = null;
    if (!wanted) return;
    const now = today();
    const auto = this.selected()?.date_from ?? (now >= b.from && now <= b.to ? now : b.from);
    this.scrollLater(wanted === 'auto' ? auto : wanted, true);
  }

  private scrollLater(day: string | null, always = false) {
    if (day) afterNextRender(() => this.scrollToDay(day, always), { injector: this.injector });
  }

  /** Rollt die Monatstafel waagerecht zu einem Tag; ist er schon zu sehen, bleibt sie stehen (außer `always`). */
  private scrollToDay(day: string, always = false) {
    const main = this.host.nativeElement.querySelector<HTMLElement>('.board-main');
    const name = main?.querySelector<HTMLElement>('.board-days .board-name');
    if (!main || !name || this.dayView()) return;
    const days = this.days();
    const index = day < days[0].day ? 0 : days.findIndex((d) => d.day === day);
    const column = main.querySelectorAll<HTMLElement>('.board-days .board-day')[index];
    if (!column) return;
    const left = column.offsetLeft - name.offsetWidth;
    const visible = left >= main.scrollLeft && left + column.offsetWidth <= main.scrollLeft + main.clientWidth - name.offsetWidth;
    // Ein Tag davor bleibt sichtbar, damit man sieht, was unmittelbar vorher liegt
    if (always || !visible) main.scrollLeft = Math.max(0, left - column.offsetWidth);
  }

  // ---------- Einteilung im Feld rechts ----------

  async select(t: BoardTrip) {
    if (t.id === this.selected()?.id || !(await this.settled())) return;
    this.show(t.id);
  }

  /** Aus der Liste links: Die Tafel rollt zum Tag der Fahrt */
  async selectFromList(t: BoardTrip) {
    await this.select(t);
    if (this.selectedId() === t.id) this.scrollLater(t.date_from);
  }

  /** „Überschneidung 01.03.“ am Anfang der Zeile: zum Tag und zur betroffenen Fahrt. Sind es mehrere Tage, führt jeder weitere Klick zum nächsten. */
  async showConflict(row: BoardRow, c: RowConflict) {
    const key = `${this.view()} ${row.id} ${c.text}`;
    const next = this.shownConflict.key === key ? (this.shownConflict.index + 1) % c.stops.length : 0;
    const { day, trip } = c.stops[next];
    await this.select(trip);
    if (this.selectedId() !== trip.id) return;
    this.shownConflict = { key, index: next };
    if (this.dayView() && day !== this.from()) {
      this.from.set(day);
      this.load();
    } else {
      this.scrollLater(day);
    }
  }

  /** „+ Fahrer 2“ am Balken: Einteilung öffnen, der Cursor steht gleich im richtigen Feld */
  async addDriver2(event: Event, t: BoardTrip) {
    event.stopPropagation();
    await this.select(t);
    if (this.selectedId() !== t.id) return;
    afterNextRender(() => document.getElementById('board_driver2')?.focus(), { injector: this.injector });
  }

  private show(id: string) {
    this.selectedId.set(id);
    this.memory.select(KEY, id);
    this.saved.set(false);
    this.panelError.set(null);
    this.fill();
    this.loadAvailability();
  }

  async closePanel() {
    if (await this.settled()) this.close();
  }

  private close() {
    this.selectedId.set(null);
    this.memory.select(KEY, null);
    this.availability.set(null);
    this.form.markAsPristine();
  }

  /** Eine angefangene Auswahl geht nie still verloren. */
  private async settled(): Promise<boolean> {
    if (!this.form.dirty) return true;
    const ok = await this.confirm.ask({
      title: 'Änderungen verwerfen?', message: 'Die Einteilung rechts ist noch nicht gespeichert.',
      confirmLabel: 'Verwerfen', cancelLabel: 'Weiter bearbeiten', danger: true,
    });
    if (ok) this.fill();
    return ok;
  }

  fill() {
    const t = this.selected();
    this.form.reset({ vehicle_id: t?.vehicle_id ?? '', driver_id: t?.driver_id ?? '', driver2_id: t?.driver2_id ?? '', starts_at: '', ends_at: '' });
    if (this.editable()) this.form.enable();
    else this.form.disable();
  }

  private loadAvailability() {
    this.availability.set(null);
    const t = this.selected();
    if (!t || !this.editable()) return;
    this.fetchAvailability(t, (a) => {
      if (this.selectedId() === t.id) this.availability.set(a);
    });
  }

  /** Ohne Antwort fehlt nur der Hinweis vorab; nach dem Speichern prüft der Server ohnehin. */
  private fetchAvailability(t: BoardTrip, done: (a: AvailabilityResult) => void) {
    if (!t.date_from) return;
    this.api.availability({ from: t.date_from, to: t.date_to, startsAt: t.starts_at, endsAt: t.ends_at, except: t.id }).subscribe({ next: done, error: () => undefined });
  }

  save() {
    const t = this.selected();
    if (!t || !this.editable() || !this.form.dirty || this.saving()) return;
    const v = this.form.getRawValue();
    // Erst das Datum: Ohne Tag gibt es weder einen Platz auf der Tafel noch eine Aussage, wer frei ist.
    if (!t.date_from) {
      const leg = t.legs[0];
      const errors: Record<string, string> = {};
      for (const key of ['starts_at', 'ends_at'] as const) if (!isCompleteMoment(v[key])) errors[key] = 'Bitte Datum und Uhrzeit angeben.';
      this.fieldErrors.set(errors);
      if (!Object.keys(errors).length) void this.store(t, { legs: [{ id: leg.id, starts_at: fromLocalInput(v.starts_at), ends_at: fromLocalInput(v.ends_at) }] }, this.startDate());
      return;
    }
    const change: AssignmentChange = { driver_id: v.driver_id || null, driver2_id: v.driver2_id || null };
    if (!t.external_company) change.vehicle_id = v.vehicle_id || null;
    void this.store(t, change);
  }

  startDate(): string {
    return momentParts(this.form.controls.starts_at.value).date;
  }

  /** Ein Weg für Feld und Ziehen. `day`: der Tag, den eine Fahrt ohne Datum gerade bekommt. Hat der Fahrer den Auftrag schon, weist ein Fenster darauf hin. */
  private async store(t: BoardTrip, change: AssignmentChange, day?: string) {
    const base = { vehicle_id: t.vehicle_id, external_company: t.external_company, driver_id: t.driver_id, driver2_id: t.driver2_id };
    this.saved.set(false);
    this.panelError.set(null);
    this.fieldErrors.set({});
    const { legs: _, ...crew } = change;
    const stay = (Object.keys(crew) as (keyof typeof crew)[]).some((k) => crew[k] !== t[k]) ? t.stay : null;
    if (stay?.issued.length || t.status === 'ausgegeben') {
      const ok = await this.confirm.ask({ ...issuedChange(stay?.issued ?? []), confirmLabel: 'Speichern', enterConfirms: true });
      if (!ok) return;
    }
    this.savedTrips.set(stay?.count ?? 1);
    this.saving.set(true);
    this.api.update(t.id, { ...change, base }).subscribe({
      next: () => {
        this.saving.set(false);
        this.stored(day);
      },
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.panelError.set(httpErrorText(e, 'Die Einteilung konnte nicht gespeichert werden.'));
        // Zeiten heißen beim Server "legs.0.starts_at"
        this.fieldErrors.set(Object.fromEntries(Object.entries(fieldErrors(e)).map(([k, text]) => [k.replace(/^legs\.0\./, ''), text])));
        // Jemand war schneller: gleich den neuen Stand zeigen
        if (fieldErrors(e)['conflict']) {
          this.form.markAsPristine();
          this.load();
        }
      },
    });
  }

  private stored(day?: string) {
    this.form.markAsPristine();
    this.saved.set(true);
    // Hat die Fahrt gerade ihr Datum bekommen und liegt es nicht im Bild, springt die Tafel dorthin.
    const b = this.board();
    if (day && b && (day < b.from || day > b.to)) this.from.set(this.firstDay(day));
    if (day) this.reveal = day;
    this.load();
  }

  // ---------- Ziehen ----------

  dragStart(event: DragEvent, t: BoardTrip, from: string | null) {
    if (!this.canEdit() || t.locked) return;
    event.dataTransfer?.setData('text/plain', t.title);
    if (event.dataTransfer) event.dataTransfer.effectAllowed = 'move';
    this.drag.set({ trip: t, from });
    this.dragAvailability.set(null);
    // Aus der Liste gezogen: Ihr Tag muss zu sehen sein, dort erscheint die Vorschau
    if (from === null && t.date_from) this.scrollToDay(t.date_from);
    this.fetchAvailability(t, (a) => {
      if (this.drag()?.trip.id === t.id) this.dragAvailability.set(a);
    });
  }

  dragOver(event: DragEvent, rowId: string) {
    if (!this.drag()) return;
    event.preventDefault();
    this.over.set(rowId);
  }

  dragEnd() {
    this.drag.set(null);
    this.over.set(null);
  }

  async drop(event: DragEvent, rowId: string) {
    event.preventDefault();
    const d = this.drag();
    this.dragEnd();
    if (!d || this.saving()) return;
    const result = dropChange(d.trip, this.view(), rowId, d.from);
    if (!result || !(await this.settled())) return;
    // Die Fahrt rechts zeigen: Dort stehen die Hinweise, und dort wählt man, was noch fehlt.
    this.show(d.trip.id);
    if ('error' in result) this.panelError.set(result.error);
    else void this.store(d.trip, result.change);
  }

  /** Während des Ziehens an jeder Zeile: frei, belegt, abwesend oder gesperrt */
  rowState(rowId: string): { css: string; text: string; title: string } | null {
    // Die eigene Fahrt zählt nicht als Belegung, sonst stünde bei Fahrer 1 „frei“
    if (this.view() === 'drivers2' && this.drag()?.trip.driver_id === rowId) return { css: 'step-todo', text: 'ist Fahrer 1', title: 'Auf dieser Fahrt schon Fahrer 1' };
    const found = this.dragAvailability();
    if (!this.drag() || !found || !this.rowUsable(rowId)) return null;
    const a = (this.view() === 'vehicles' ? found.vehicles : found.drivers)[rowId];
    if (!a) return { css: 'step-done', text: 'frei', title: 'frei' };
    return { css: 'step-todo', text: { busy: 'belegt', absent: 'abwesend', blocked: 'gesperrt', tight: 'knapp', same_day: 'fährt am selben Tag' }[a.state], title: a.text };
  }

  /** Auf Archivierte und Fremdunternehmer lässt sich nicht einteilen */
  rowUsable(rowId: string): boolean {
    return this.rows().some((r) => r.id === rowId && !r.archived && r.id !== 'fremd');
  }

  /** Gehört der Tag (Spalte ab 0) zur gezogenen Fahrt? */
  isDragDay(i: number): boolean {
    const d = this.dragDays();
    return !!d && i >= d.start && i < d.start + d.span;
  }

  isDragHour(hour: number): boolean {
    const d = this.dragHours();
    return !!d && touchesHour(d, hour);
  }

  /** Vorschau nur in der Zeile unter der Maus, und nicht dort, wo die Fahrt schon steht */
  showsPreview(rowId: string): boolean {
    return this.over() === rowId && this.drag()?.from !== rowId && this.rowUsable(rowId) && !!this.dragDays();
  }

  /** Schmaler Spalt, damit zwei Fahrten direkt hintereinander nicht wie eine aussehen */
  barWidth(hours: BarHours | null): string | null {
    return hours ? `calc(${hours.width}% - 2px)` : null;
  }

  /** Standtage einer Reise innerhalb ihres Balkens */
  standing(bar: BoardBar) {
    return standingParts(this.board()!, bar);
  }

  legsToday(t: BoardTrip): string[] {
    return legsOfDay(t, this.board()!.from);
  }

  readonly partners = barPartners;
  readonly canAdd = canAddDriver2;

  /** Der Bus ist in dieser Zeit gesperrt: Dann führt eine Taste zur Sperre */
  blocked(t: BoardTrip): boolean {
    return t.conflicts.some((c) => c.state === 'blocked');
  }

  barTitle(t: BoardTrip): string {
    const who = [t.vehicle ?? t.external_company, t.driver, t.driver2].filter(Boolean).join(', ');
    const legs = (t.legs.length > 1 ? t.legs : []).map((l) => `${periodText(l)}: ${l.title}`);
    return [t.title, t.destination ? `Ziel: ${t.destination}` : '', t.customer, periodText(t), ...legs, who, this.state(t).label, ...t.warnings].filter(Boolean).join('\n');
  }
}
