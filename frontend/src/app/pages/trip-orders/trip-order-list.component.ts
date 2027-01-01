import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { tap } from 'rxjs';
import { AuthService } from '../../core/auth.service';
import { httpErrorText } from '../../core/http-error';
import { ListMemory } from '../../core/list-memory.service';
import { PrintPreviewService } from '../../core/print-preview.service';
import { TRIP_ORDER_STATUS, TRIP_STEPS, TripOrder, TripOrderService, TripStep, statusBadge, tripStepLink, tripStepQuery } from '../../core/trip-order.service';
import { CustomerNameComponent } from '../../shared/customer-name.component';
import { HighlightComponent } from '../../shared/highlight.component';
import { RevealCurrentDirective } from '../../shared/reveal-current.directive';
import { ListSearchDirective, RowNavDirective } from '../../shared/row-nav.directive';

const KEY = 'fahrtauftraege';
/** Laufende: jede Fahrt, bis ihre Rechnung bezahlt ist. Zu tun: nur, wo jetzt etwas zu tun ist. Alle: der ganze Bestand. */
type ListView = 'running' | 'todo' | 'all';
type ListParams = { q: string; view: ListView; status: string; step: TripStep | ''; page: number };

/**
 * Fahrtaufträge nach dem Tabellen-Muster (docs/ClaudeCodePatterns/TableViewPattern.md). Der SERVER sucht und blättert.
 * Abweichung vom Muster wie bei Belegen und Reisen: feste Reihenfolge (die nächste Fahrt zuerst, vergangene am Ende), keine sortierbaren Spaltenköpfe.
 * Startansicht ist „Laufende“: Eine Fahrt bleibt dort, bis ihre Rechnung bezahlt ist, damit auch eine Vertretung nichts übersieht.
 * Fahrtaufträge entstehen mit der festgeschriebenen Auftragsbestätigung; nur regelmäßige Fahrten legt man selbst an.
 */
@Component({
  selector: 'app-trip-order-list',
  imports: [DatePipe, FormsModule, RouterLink, CustomerNameComponent, HighlightComponent, RowNavDirective, ListSearchDirective, RevealCurrentDirective],
  templateUrl: './trip-order-list.component.html',
  host: { class: 'list-page' },
})
export class TripOrderListComponent implements OnInit {
  private api = inject(TripOrderService);
  private router = inject(Router);
  private memory = inject(ListMemory);
  private route = inject(ActivatedRoute);
  private printPreview = inject(PrintPreviewService);
  private auth = inject(AuthService);

  canCreate = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  q = '';
  status = '';
  view = signal<ListView>('running');
  /** Ansichten „Laufende“ und „Zu tun“: nur dieser Schritt; leer = jeder */
  step: TripStep | '' = '';
  /** Nur die Fahrtaufträge einer Reise (Link von der Reise); leer = alle */
  journeyId = signal('');
  page = signal(1);
  lastPage = signal(1);
  total = signal(0);
  /** Ansicht „Zu tun“: laufende Fahrten, bei denen gerade nichts zu tun ist */
  waiting = signal(0);
  /** Seite, auf der die vergangenen, noch offenen Fahrten beginnen */
  pastPage = signal(0);
  rows = signal<TripOrder[]>([]);
  currentId = signal<string | null>(this.memory.current(KEY));
  loaded = signal(false);
  loading = signal(false);
  error = signal<string | null>(null);
  /** Nach „Regelmäßige Fahrten anlegen“: was dabei entstanden ist */
  message = signal<string | null>(history.state?.seriesMessage ?? null);
  /** Der Suchbegriff, zu dem die angezeigte Liste gehört (Grundlage der Markierung) */
  shownQuery = signal('');

  readonly statuses = TRIP_ORDER_STATUS;
  readonly badge = statusBadge;
  readonly stepLink = tripStepLink;
  readonly stepQuery = tripStepQuery;
  /** Planen darf die Buchhaltung nicht, ihr Filter zeigt nur ihre Schritte */
  steps = computed(() => TRIP_STEPS.filter((s) => (!s.planning || this.canCreate()) && (!s.waiting || this.view() === 'running')));

  private requestNo = 0;
  private timer?: ReturnType<typeof setTimeout>;

  ngOnInit() {
    const journey = this.route.snapshot.queryParamMap.get('journey_id') ?? '';
    // Die Startseite zeigt gleich die Fahrten eines Schritts, zum Beispiel alle umzuplanenden
    const step = this.route.snapshot.queryParamMap.get('step');
    const wanted = TRIP_STEPS.find((s) => s.value === step)?.value;
    const saved = journey || wanted ? undefined : this.memory.params<ListParams>(KEY);
    this.journeyId.set(journey);
    // Ein Link von einer Reise zeigt deren Aufträge von vorn, nicht den gemerkten Stand der Liste.
    this.q = journey ? '' : (saved?.q ?? '');
    this.status = journey ? '' : (saved?.status ?? '');
    this.view.set(journey ? 'all' : (saved?.view ?? 'running'));
    this.step = journey ? '' : (wanted ?? saved?.step ?? '');
    this.page.set(journey ? 1 : (saved?.page ?? 1));
    this.load();
  }

  /** Zwischenüberschrift über der Zeile, wenn hier ein neuer Abschnitt beginnt */
  heading(i: number): string | null {
    const rows = this.rows();
    const period = rows[i].period;
    if (this.journeyId() || !period || (i > 0 && rows[i - 1].period === period)) return null;
    return { upcoming: 'Kommende Fahrten', none: 'Noch ohne Datum', past: this.view() === 'all' ? 'Vergangene Fahrten' : 'Vergangene Fahrten, noch offen' }[period];
  }

  select(id: string) {
    this.currentId.set(id);
    this.memory.select(KEY, id);
  }

  open(id: string) {
    const row = this.rows().find((o) => o.id === id);
    // Eine zusammengefasste Zeile öffnet die gemeinsame Rechnung, dort stehen alle Fahrten
    if (row?.group) void this.router.navigate(tripStepLink(row), { queryParams: tripStepQuery(row) });
    else void this.router.navigate(['/fahrtauftraege', id]);
  }

  /** Enter in der Suche, bevor die Verzögerung abgelaufen ist: sofort suchen. */
  searchNow() {
    clearTimeout(this.timer);
    if (this.q.trim() !== this.shownQuery()) this.reload();
  }

  onSearch() {
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.reload(), 300);
  }

  reload() {
    this.page.set(1);
    this.load();
  }

  showAll() {
    this.journeyId.set('');
    this.reload();
  }

  showView(view: ListView) {
    this.view.set(view);
    if (view === 'todo' && TRIP_STEPS.find((s) => s.value === this.step)?.waiting) this.step = '';
    this.reload();
  }

  refresh() {
    this.load();
  }

  go(p: number) {
    this.page.set(p);
    this.load();
  }

  /** Druckvorschau der Fahrer-Fassung (Aktionsspalte). Laden, Fehler und Drucken übernimmt die Vorschau. */
  openPdf(o: TripOrder) {
    this.printPreview.open({
      title: `Fahrtauftrag ${o.number ?? o.title}`,
      filename: `${o.number ?? 'Fahrtauftrag-Entwurf'}.pdf`,
      // Mit dem neuen Ausdruck gilt „geändert“ im Server als erledigt
      load: () => this.api.pdf(o.id).pipe(tap(() => o.next_step?.step === 'informieren' && this.load())),
    });
  }

  private load() {
    this.loading.set(true);
    this.error.set(null);
    const query = this.q.trim();
    const request = ++this.requestNo;
    const all = this.view() === 'all';
    this.api.list({ q: query, status: all ? this.status : '', step: all ? '' : this.step || (this.view() === 'todo' ? 'zu_tun' : 'laufend'), journeyId: this.journeyId(), page: this.page() }).subscribe({
      next: (p) => {
        if (request !== this.requestNo) return;
        this.page.set(p.current_page);
        this.rows.set(p.data);
        this.shownQuery.set(query);
        if (!this.journeyId()) this.memory.saveParams(KEY, { q: query, view: this.view(), status: this.status, step: this.step, page: this.page() } satisfies ListParams);
        this.lastPage.set(p.last_page);
        this.total.set(p.trips ?? p.total);
        this.waiting.set(p.waiting ?? 0);
        this.pastPage.set(p.past_page ?? 0);
        this.loaded.set(true);
        this.loading.set(false);
      },
      error: (e: HttpErrorResponse) => {
        if (request !== this.requestNo) return;
        this.error.set(httpErrorText(e, 'Die Fahrtaufträge konnten nicht geladen werden.'));
        this.loading.set(false);
      },
    });
  }
}
