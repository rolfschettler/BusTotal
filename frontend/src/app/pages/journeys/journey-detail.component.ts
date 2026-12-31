import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe, DecimalPipe, NgTemplateOutlet } from '@angular/common';
import { Component, ElementRef, OnInit, computed, effect, inject, signal, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { Observable } from 'rxjs';
import { AuthService } from '../../core/auth.service';
import { BackNavigation } from '../../core/back-navigation.service';
import { ConfirmService } from '../../core/confirm.service';
import { httpErrorText } from '../../core/http-error';
import { JourneyDetail, JourneyDetailSection, JourneyService, SectionState } from '../../core/journey.service';
import { statusBadge } from '../../core/trip-order.service';
import { DocumentService, documentState } from '../../core/document.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { CustomerPickerComponent, PickedCustomer } from '../../shared/customer-picker.component';
import { RouteLineComponent } from '../../shared/route-line.component';
import { formatDuration } from '../route-planning/route-planning-view';
import { formatAmount } from '../documents/document-calc';
import { OrderRestartModalComponent } from '../documents/order-restart-modal.component';
import { JourneyCancelModalComponent } from './journey-cancel-modal.component';
import { RouteCopyModalComponent, isPlanned } from './route-copy-modal.component';
import { journeyLine } from './journey-line';
import { isOver, StepAction, journeyStep, replacedBy } from './journey-step';
import { stageLabel } from './journey-list.component';

/** Bezeichnungen der Belegarten für die Kette. */
const TYPE_LABELS: Record<string, string> = {
  angebot: 'Angebot',
  auftragsbestaetigung: 'Auftragsbestätigung',
  anzahlung: 'Anzahlungsrechnung',
  rechnung: 'Rechnung',
  gutschrift: 'Stornorechnung',
};

const STATE_LABELS: Record<SectionState, string> = { neu: 'neu', geaendert: 'geändert', aktuell: 'aktuell', von_hand: 'Preis von Hand', ohne_preis: 'ohne Preis' };

/**
 * Die Reise: Hier plant man sie Schritt für Schritt. Name und Kunde ändern, Strecken hinzufügen, ändern und entfernen
 * (Hinfahrt, Fahrten vor Ort, Rückfahrt) und aus ihnen das Angebot erstellen. Ändert man später eine Strecke, gleicht
 * „Angebot aktualisieren“ die Positionen dieser Strecke im Entwurf ab; nach dem Festschreiben heißt es „Angebot bearbeiten“, nach der Zusage „Stornieren und neu“. Dazu die Belege und der nächste Schritt.
 */
@Component({
  selector: 'app-journey-detail',
  imports: [DatePipe, DecimalPipe, NgTemplateOutlet, FormsModule, RouterLink, HelpLinkComponent, CustomerPickerComponent, RouteLineComponent],
  templateUrl: './journey-detail.component.html',
  host: { class: 'form-page form-page-record' },
})
export class JourneyDetailComponent implements OnInit {
  private api = inject(JourneyService);
  private documents = inject(DocumentService);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private auth = inject(AuthService);
  private confirm = inject(ConfirmService);
  private modals = inject(NgbModal);
  private backNav = inject(BackNavigation);

  journey = signal<JourneyDetail | null>(null);
  loading = signal(true);
  error = signal<string | null>(null);
  /** Meldung nach einer Aktion (Erfolg oder Fehler) */
  message = signal<{ ok: boolean; text: string } | null>(
    // Rückkehr aus der Streckenplanung nach „Speichern“
    history.state?.sectionSaved ? { ok: true, text: 'Strecke gespeichert.' } : history.state?.rideSaved ? { ok: true, text: 'Fahrt gespeichert.' } : null,
  );

  /** Planen (Strecken, Kunde, Angebot) dürfen Admin und Disponent; Buchhaltung sieht nur. */
  canPlan = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  cancelled = computed(() => this.journey()?.state === 'abgesagt');
  /** Strecken und Angebot ändern: nur mit Berechtigung und solange die Reise nicht abgesagt ist. */
  canChange = computed(() => this.canPlan() && !this.cancelled());

  /** Warum sich die Strecken nicht mehr ändern lassen (Zusage, Rechnung, Rückerfassung); steht einmal da, die Tasten dazu fehlen dann. */
  locked = computed(() => (this.canChange() ? (this.journey()?.quote.locked ?? null) : null));

  canEditSection = computed(() => this.canChange() && !this.locked());

  /** Einzelne Fahrt nach Strecke: Jede Zeile ist die Strecke eines Busses, eine weitere gibt es nicht. */
  byRoute = computed(() => !this.journey()?.collection && (this.journey()?.sections ?? []).some((s) => s.by_route));
  /** Ist Kopieren schon der nächste Schritt, steht die Taste nicht noch einmal da */
  canCopy = computed(() => (this.byRoute() || !!this.journey()?.collection) && this.step()?.action?.kind !== 'copy' && this.canEditSection() && this.journey()!.sections.some((s) => s.by_route && isPlanned(s) && !s.ride?.included));

  async copyRoute() {
    const j = this.journey();
    if (!j || this.busy()) return;
    const updated = await RouteCopyModalComponent.ask(this.modals, j);
    if (!updated) return;
    this.journey.set(updated);
    this.notify(true, 'Strecke kopiert.');
  }

  /** „Bus 1, Bus 2“ */
  busNames = (s: JourneyDetailSection) => (s.ride?.bus_numbers ?? []).map((n) => `Bus ${n}`).join(', ');

  /** Die Hin- und Rückfahrt, mit der ein Ausflug abgerechnet wird */
  homeTitle = (s: JourneyDetailSection) =>
    this.journey()?.sections.find((x) => x.ride?.way === 'hin_rueck' && x.ride.bus_numbers.some((n) => s.ride!.bus_numbers.includes(n)) && x.start_on! <= s.start_on! && (x.ride.ends_on ?? x.start_on!) >= s.start_on!)?.title ?? '';

  kilometres(s: JourneyDetailSection): string | null {
    const km = s.trip ? s.trip.loaded_km + s.trip.empty_km : s.own?.loaded_km;
    return km ? `${km.toLocaleString('de-DE', { maximumFractionDigits: 1 })} km geplant${(s.drivers ?? 1) > 1 ? `, ${s.drivers} Fahrer` : ''}` : null;
  }

  /** Nach Strecke hat jeder Bus eine Zeile: Fahren mehrere, entfällt nur dieser Bus */
  private sharesRide = (s: JourneyDetailSection) => (this.journey()?.sections ?? []).filter((x) => x.ride && x.ride.id === s.ride?.id).length > 1;
  removeLabel = (s: JourneyDetailSection) => (s.ride ? (this.sharesRide(s) ? 'Bus aus dieser Fahrt entfernen' : 'Fahrt entfernen') : s.by_route ? 'Bus entfernen' : 'Strecke entfernen');

  /** Die einzige Strecke eines festgeschriebenen Belegs bleibt: Findet die Reise nicht statt, wird sie abgesagt. */
  canRemoveSection(id: string): boolean {
    const j = this.journey();
    // Eine Fahrt braucht mindestens einen Bus
    if (this.byRoute() && j!.sections.length === 1) return false;
    return this.canChange() && !this.locked() && !(j?.sections.length === 1 && !!j.quote.issued_id && this.stateOf(id) !== 'neu');
  }

  /** Die Haltestellen der Reise für den Linienplan. */
  line = computed(() => {
    const j = this.journey();
    return j ? journeyLine(j) : [];
  });

  /** „Zurück“: dorthin, wo man hergekommen ist. */
  back() {
    void this.backNav.back('/reisen');
  }

  // ---- Umbenennen ----
  editing = signal(false);
  draftTitle = signal('');
  saving = signal(false);
  renameError = signal<string | null>(null);
  renamed = signal(false);
  private titleInput = viewChild<ElementRef<HTMLInputElement>>('titleInput');

  constructor() {
    // Das Feld entsteht erst nach dem Umschalten: sobald es da ist, bekommt es den Fokus und der Name ist markiert, damit man sofort lostippen kann.
    effect(() => {
      const el = this.titleInput()?.nativeElement;
      if (el && this.editing()) {
        el.focus();
        // ngModel schreibt den Wert erst einen Augenblick später ins Feld; erst danach hält die Markierung.
        setTimeout(() => el.select());
      }
    });
  }

  startRename() {
    this.draftTitle.set(this.journey()?.title ?? '');
    this.renameError.set(null);
    this.renamed.set(false);
    this.editing.set(true);
  }

  cancelRename() {
    this.editing.set(false);
    this.renameError.set(null);
  }

  saveRename() {
    const j = this.journey();
    const title = this.draftTitle().trim();
    if (!j || this.saving()) return;
    if (!title) {
      this.renameError.set('Bitte einen Namen für die Reise eingeben.');
      return;
    }
    if (title === j.title) {
      this.cancelRename();
      return;
    }
    this.saving.set(true);
    this.renameError.set(null);
    this.api.rename(j.id, title).subscribe({
      next: (d) => {
        this.journey.set(d);
        this.saving.set(false);
        this.editing.set(false);
        this.renamed.set(true);
      },
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.renameError.set(httpErrorText(e, 'Der Name konnte nicht gespeichert werden.'));
      },
    });
  }

  // ---- Kunde ----
  customerEditing = signal(false);

  /** Kunde gewählt: sofort an der Reise speichern (er steht auf keinem festgeschriebenen Beleg, der hat seine Kopie). */
  pickCustomer(c: PickedCustomer) {
    const j = this.journey();
    if (!j) return;
    this.api.update(j.id, { title: j.title, customer_id: c.id }).subscribe({
      next: (d) => {
        this.journey.set(d);
        this.customerEditing.set(false);
        this.notify(true, 'Kunde gespeichert. Ein Angebot, das es schon gibt, behält seinen bisherigen Kunden.');
      },
      error: (e: HttpErrorResponse) => this.notify(false, httpErrorText(e, 'Der Kunde konnte nicht gespeichert werden.')),
    });
  }

  // ---- Strecken ----
  busy = signal(false);

  // ---- Absagen ----
  /** Absagen heißt „findet nicht statt“: Sind alle Fahrten rückerfasst, hat sie stattgefunden. */
  canCancel = computed(() => {
    const trips = (this.journey()?.trip_order_list ?? []).filter((t) => !t.cancelled_at);
    return this.journey()?.state === 'laufend' && !(trips.length > 0 && trips.every((t) => t.status === 'erledigt'));
  });

  /** Datum, Grund und Folgen stehen in einem eigenen Fenster; es liefert die abgesagte Reise zurück. */
  openCancel() {
    const j = this.journey();
    if (!j || this.busy()) return;
    const ref = this.modals.open(JourneyCancelModalComponent, { centered: true, size: 'lg' });
    (ref.componentInstance as JourneyCancelModalComponent).journey = j;
    ref.result.then(
      (updated: JourneyDetail) => {
        this.journey.set(updated);
        this.notify(true, 'Reise abgesagt.');
      },
      () => undefined,
    );
  }

  async reactivate() {
    const j = this.journey();
    if (!j || this.busy()) return;
    const orders = j.trip_orders.cancelled;
    const ok = await this.confirm.ask({
      title: 'Absage zurücknehmen',
      message: `Die Reise „${j.title}“ gilt wieder als laufend.` + (orders
        ? ` ${orders === 1 ? 'Der Fahrtauftrag gilt' : `Die ${orders} Fahrtaufträge gelten`} wieder wie vor der Absage. Bitte informieren Sie die Fahrer erneut.`
        : ''),
      confirmLabel: 'Absage zurücknehmen',
    });
    if (!ok) return;
    this.busy.set(true);
    this.api.reactivate(j.id).subscribe({
      next: (d) => {
        this.busy.set(false);
        this.journey.set(d);
        this.notify(true, 'Absage zurückgenommen.');
      },
      error: (e: HttpErrorResponse) => {
        this.busy.set(false);
        this.notify(false, httpErrorText(e, 'Die Absage konnte nicht zurückgenommen werden.'));
      },
    });
  }

  stateOf(sectionId: string): SectionState | null {
    return this.journey()?.quote.sections.find((s) => s.id === sectionId)?.state ?? null;
  }
  readonly stateLabels = STATE_LABELS;

  // ---- Abgleich ----
  /** Strecken aus einem Beleg von Hand, die noch niemand geplant hat */
  unplanned = computed(() => (this.journey()?.route_check ?? []).filter((c) => c.kind === 'nicht_geplant'));
  /** Was zwischen Auftrag, Strecke und Fahrtauftrag abweicht, das Dringende zuerst */
  differences = computed(() => {
    const rank = { rueckfahrt_fehlt: 0, zu_knapp: 1, nicht_geplant: 2 };
    return (this.journey()?.route_check ?? []).filter((c) => c.kind !== 'nicht_geplant').sort((a, b) => rank[a.kind] - rank[b.kind]);
  });

  /** „Nur Hinfahrt“: Die Strecke ist so richtig, der Abgleich fragt nicht mehr nach der Rückfahrt. */
  confirmOneWay(sectionId: string) {
    const j = this.journey();
    if (!j || this.busy()) return;
    this.busy.set(true);
    this.api.updateSection(j.id, sectionId, { one_way: true }).subscribe({
      next: (d) => {
        this.busy.set(false);
        this.journey.set(d);
        this.notify(true, 'Gespeichert: Die Gäste fahren nur hin.');
      },
      error: (e: HttpErrorResponse) => {
        this.busy.set(false);
        this.notify(false, httpErrorText(e, 'Das konnte nicht gespeichert werden.'));
      },
    });
  }

  /** Löschen geht, solange es nur Entwürfe gibt; festgeschriebene Belege bleiben erhalten. */
  canDelete = computed(() => (this.journey()?.documents ?? []).every((d) => d.status === 'entwurf'));

  async deleteJourney() {
    const j = this.journey();
    if (!j || this.busy() || !this.canDelete()) return;
    const drafts = j.documents.length;
    const parts = [
      `${j.sections.length} ${j.collection ? (j.sections.length === 1 ? 'Fahrt' : 'Fahrten') : j.sections.length === 1 ? 'Strecke' : 'Strecken'}`,
      ...(drafts ? [`${drafts === 1 ? 'der Beleg' : `die ${drafts} Belege`} (${j.documents.map((d) => this.typeLabel(d.type)).join(', ')}), noch nicht festgeschrieben`] : []),
    ];
    const ok = await this.confirm.ask({
      title: 'Reise löschen',
      message: `Die Reise „${j.title}“ endgültig löschen? Dabei werden auch ${parts.join(' und ')} gelöscht. Das lässt sich nicht rückgängig machen.`,
      confirmLabel: 'Reise löschen',
      danger: true,
    });
    if (!ok) return;
    this.busy.set(true);
    this.api.remove(j.id).subscribe({
      next: () => void this.router.navigate(['/reisen']),
      error: (e: HttpErrorResponse) => {
        this.busy.set(false);
        this.notify(false, httpErrorText(e, 'Die Reise konnte nicht gelöscht werden.'));
      },
    });
  }

  async removeSection(s: JourneyDetailSection) {
    const j = this.journey();
    if (!j || this.busy()) return;
    const inDraft = this.stateOf(s.id) !== 'neu' && !!j.quote.draft_id;
    const what = s.ride ? (this.sharesRide(s) ? `Bus ${s.bus_no} aus „${s.title}“` : `„${s.title}“`) : s.by_route ? `Bus ${s.bus_no} mit seiner Strecke` : `Die Strecke „${s.title}“`;
    const ok = await this.confirm.ask({
      title: this.removeLabel(s),
      message: j.quote.issued_id && !j.quote.draft_id && this.stateOf(s.id) !== 'neu'
        ? `${what} aus der Reise entfernen? Der festgeschriebene Beleg nennt sie weiter, bis Sie das Angebot bearbeiten und neu festschreiben.`
        : inDraft
        ? `${what} aus der Reise entfernen? Ihre Positionen verschwinden auch aus dem Entwurf.`
        : `${what} aus der Reise entfernen?`,
      confirmLabel: 'Entfernen',
      danger: true,
    });
    if (!ok) return;
    this.busy.set(true);
    this.api.removeSection(j.id, s.id).subscribe({
      next: (d) => {
        this.busy.set(false);
        this.journey.set(d);
        this.notify(true, s.ride && !this.sharesRide(s) ? 'Fahrt entfernt.' : s.by_route ? 'Bus entfernt.' : 'Strecke entfernt.');
      },
      error: (e: HttpErrorResponse) => {
        this.busy.set(false);
        this.notify(false, httpErrorText(e, 'Die Strecke konnte nicht entfernt werden.'));
      },
    });
  }

  // ---- Angebot ----
  /** Titel der Strecken, die sich seit der Berechnung geändert haben (ihre Positionen werden beim Abgleich neu berechnet). */
  changedTitles = computed(() => {
    const j = this.journey();
    if (!j) return [];
    return j.sections.filter((s) => this.stateOf(s.id) === 'geaendert').map((s) => (s.by_route ? `Bus ${s.bus_no}: ${s.title}` : s.title));
  });

  /** Angebot oder Auftrag aus den Strecken (siehe `QuoteStatus.action`). Stehen von Hand geänderte Preise auf dem Spiel, erst nachfragen. */
  async quote(type: 'angebot' | 'auftragsbestaetigung' = 'angebot') {
    const j = this.journey();
    if (!j || this.busy()) return;
    const changed = this.changedTitles();
    if (j.quote.action !== 'create' && changed.length) {
      const ok = await this.confirm.ask({
        title: this.quoteLabel(),
        message: `${changed.length === 1 ? 'Die Strecke wird' : 'Die Strecken werden'} neu gerechnet: ${changed.map((t) => `„${t}“`).join(', ')}. Preise oder Texte, die Sie dort von Hand geändert haben, gehen dabei verloren. Alle anderen Positionen bleiben, wie sie sind. Fortfahren?`,
        confirmLabel: 'Neu rechnen',
      });
      if (!ok) return;
    }
    this.open(this.api.quote(j.id, type), 'Der Beleg konnte nicht erstellt werden.');
  }

  /** Taste für eine neue Fassung oder den Abgleich des Entwurfs */
  quoteLabel(): string {
    const q = this.journey()?.quote;
    if (q?.action === 'new_offer') return 'Angebot bearbeiten';
    return q?.draft_type === 'auftragsbestaetigung' ? 'Auftrag aktualisieren' : 'Angebot aktualisieren';
  }

  /** Einen Beleg anlegen oder ändern und ihn dann öffnen */
  private open(request: Observable<{ id: string }>, errorText: string) {
    this.busy.set(true);
    request.subscribe({
      next: (r) => {
        this.busy.set(false);
        void this.router.navigate(['/belege', r.id]);
      },
      error: (e: HttpErrorResponse) => {
        this.busy.set(false);
        this.notify(false, httpErrorText(e, errorText));
      },
    });
  }

  /** Entwurf einer geänderten Fassung: Nummer des Belegs, der bis zum Festschreiben gilt */
  replaces(d: JourneyDetail['documents'][number]): string | null {
    return replacedBy(d, this.journey()!.documents)?.number ?? null;
  }

  /** Die Taste im Kasten „Nächster Schritt“ */
  doStep(a: StepAction) {
    if (a.kind === 'quote') void this.quote();
    else if (a.kind === 'copy') void this.copyRoute();
    else if (a.kind === 'order') this.open(this.documents.convert(a.documentId!, 'auftragsbestaetigung'), 'Die Auftragsbestätigung konnte nicht erstellt werden.');
    else if (a.kind === 'invoice') this.open(this.documents.convert(a.documentId!, 'rechnung'), 'Die Rechnung konnte nicht erstellt werden.');
    else void this.router.navigate(a.link!, { queryParams: a.queryParams, fragment: a.fragment });
  }

  readonly amount = formatAmount;
  readonly duration = formatDuration;
  readonly stageLabel = stageLabel;
  readonly badge = statusBadge;
  readonly documentState = documentState;
  typeLabel = (t: string) => TYPE_LABELS[t] ?? t;

  /** Zahlungen buchen und Rechnungen festschreiben dürfen Administrator und Buchhaltung. */
  private canBook = computed(() => ['admin', 'buchhaltung'].includes(this.auth.user()?.role ?? ''));

  step = computed(() => {
    const j = this.journey();
    return j ? journeyStep(j, { plan: this.canPlan(), book: this.canBook() }) : null;
  });

  /** „Weitere Strecke“ oben rechts. Fehlt noch die erste, ist sie der nächste Schritt und steht im Kasten. Nach der Fahrt entfällt sie. */
  canAddRide = computed(() => !!this.journey()?.collection && this.canEditSection() && !!this.journey()?.sections.length);

  canAddSection = computed(() => this.canChange() && !this.journey()?.collection && !this.byRoute() && !isOver(this.journey()!) && !this.journey()?.quote.locked && (!!this.journey()?.sections.length || !!this.journey()?.documents.length));

  /** „Stornieren und neu“: der Weg, einen zugesagten Auftrag zu ändern */
  canRestart = computed(() => this.canPlan() && this.journey()?.quote.action === 'restart');

  async restart() {
    const j = this.journey();
    if (!j || this.busy()) return;
    const id = await OrderRestartModalComponent.ask(this.modals, j.quote.issued_id!, j);
    if (id) void this.router.navigate(['/belege', id]);
  }

  /** Ein neues Angebot ist möglich, ohne dass sich Strecken geändert haben (etwa für einen anderen Preis). */
  canRevise = computed(() => {
    const q = this.journey()?.quote;
    return this.canPlan() && q?.action === 'new_offer' && this.step()?.action?.kind !== 'quote';
  });

  private notify(ok: boolean, text: string) {
    this.message.set({ ok, text });
  }

  ngOnInit() {
    const id = this.route.snapshot.paramMap.get('id')!;
    this.api.get(id).subscribe({
      next: (j) => {
        this.journey.set(j);
        this.loading.set(false);
      },
      error: (e: HttpErrorResponse) => {
        this.error.set(httpErrorText(e, 'Die Reise konnte nicht geladen werden.'));
        this.loading.set(false);
      },
    });
  }
}
