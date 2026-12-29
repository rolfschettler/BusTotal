import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { httpErrorText } from '../../core/http-error';
import { ListMemory } from '../../core/list-memory.service';
import { Process, ProcessService, ProcessSort, ProcessView } from '../../core/process.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { CustomerNameComponent } from '../../shared/customer-name.component';
import { hasHit } from '../../shared/highlight';
import { HighlightComponent } from '../../shared/highlight.component';
import { RevealCurrentDirective } from '../../shared/reveal-current.directive';
import { ListSearchDirective, RowNavDirective } from '../../shared/row-nav.directive';
import { DocumentsViewSwitchComponent } from './documents-view-switch.component';
import { CellLine, NextStep, invoiceCell, doneText, waitText, nextStep, offerCell, orderCell, processLink, shortDate, tripCell } from './process-row';

const KEY = 'vorgaenge';

type ProcessOrder = 'next' | 'departure-asc' | 'departure-desc' | 'customer-asc' | 'customer-desc';
type ProcessListParams = { q: string; view: ProcessView; from: string; to: string; order: ProcessOrder; page: number };

interface Row {
  process: Process;
  dates: string;
  cells: CellLine[][];
  next: NextStep | null;
  /** Statt einer Taste: alles erledigt */
  done: string | null;
  /** Statt einer Taste: Der Kunde ist dran */
  wait: string | null;
  /** Was nachzufassen ist (Angebot ohne Antwort, Zahlung überfällig oder bald fällig) */
  follow: { text: string; tone: 'danger' | 'warn' }[];
  /** Ort, den die Suche trifft, obwohl er in der Zeile nicht steht */
  hiddenPlace: string | null;
}

/**
 * Vorgangsliste (Startansicht unter „Belege“), Tabellen-Muster: je Fahrt eine mehrzeilige Zeile mit Angebot, Auftrag,
 * Fahrtauftrag, Rechnung und dem nächsten Schritt. Der SERVER sucht, sortiert und blättert.
 */
@Component({
  selector: 'app-process-list',
  imports: [FormsModule, RouterLink, HelpLinkComponent, CustomerNameComponent, HighlightComponent, RowNavDirective, ListSearchDirective, RevealCurrentDirective, DocumentsViewSwitchComponent],
  templateUrl: './process-list.component.html',
  host: { class: 'list-page' },
})
export class ProcessListComponent implements OnInit {
  private api = inject(ProcessService);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  private memory = inject(ListMemory);
  private auth = inject(AuthService);

  /** `hint`: Tooltip der Taste (was wird gezeigt, wer ist dran). Ausführlich in der Hilfe „belege#ansichten“; beide gleich halten. */
  readonly views: { value: ProcessView; label: string; hint: string }[] = [
    { value: 'laufende', label: 'Laufende', hint: 'Alle Vorgänge, die noch nicht abgeschlossen oder abgesagt sind.\nWer ist dran? Sie oder der Kunde.' },
    { value: 'zu_tun', label: 'Zu tun', hint: 'Hier wartet Arbeit auf Sie, zum Beispiel: Entwurf festschreiben, Fahrt einteilen, Rechnung erstellen.\nWer ist dran? Sie.' },
    { value: 'nachfassen', label: 'Nachfassen', hint: 'Hier fehlt eine Antwort oder eine Zahlung: Angebot ohne Antwort, Rechnung überfällig oder bald fällig.\nWer ist dran? Der Kunde. Fragen Sie nach.' },
    { value: 'abgeschlossen', label: 'Abgeschlossen', hint: 'Fahrt vorbei und Rechnung bezahlt, oder der Kunde hat das Angebot abgelehnt.\nWer ist dran? Niemand, alles erledigt.' },
    { value: 'abgesagt', label: 'Abgesagt', hint: 'Reisen, die Sie abgesagt haben.\nWer ist dran? Niemand, die Fahrt findet nicht statt.' },
    { value: 'alle', label: 'Alle', hint: 'Der ganze Bestand: laufende, abgeschlossene und abgesagte Vorgänge.' },
  ];

  q = '';
  from = '';
  to = '';
  order: ProcessOrder = 'next';
  view = signal<ProcessView>('laufende');

  page = signal(1);
  lastPage = signal(1);
  total = signal(0);
  otherMatches = signal(0);

  private processes = signal<Process[]>([]);
  currentId = signal<string | null>(this.memory.current(KEY));
  loaded = signal(false);
  loading = signal(false);
  error = signal<string | null>(null);
  shownQuery = signal('');

  rows = computed<Row[]>(() => {
    const role = this.auth.user()?.role ?? '';
    const rights = { plan: ['admin', 'disponent'].includes(role), book: ['admin', 'buchhaltung'].includes(role) };
    const today = new Date().toLocaleDateString('sv-SE');
    return this.processes().map((p) => ({
      process: p,
      dates: p.date_from
        ? shortDate(p.date_from) + (p.date_to && p.date_to !== p.date_from ? ` – ${shortDate(p.date_to)}` : '')
        : 'Noch ohne Datum',
      cells: [offerCell(p), orderCell(p), tripCell(p), invoiceCell(p)],
      next: nextStep(p, rights, today),
      done: doneText(p, today),
      wait: waitText(p),
      follow: p.attention.follow_up.map((f) => ({ text: f.text, tone: f.kind === 'zahlung' ? 'danger' as const : 'warn' as const })),
      hiddenPlace: this.hiddenPlace(p),
    }));
  });

  private requestNo = 0;
  private timer?: ReturnType<typeof setTimeout>;

  ngOnInit() {
    const saved = this.memory.params<ProcessListParams>(KEY);
    if (saved) {
      this.q = saved.q;
      this.from = saved.from;
      this.to = saved.to;
      this.view.set(saved.view);
      this.order = saved.order;
      this.page.set(saved.page);
    }
    // Sprung von der Startseite: /belege?ansicht=zu_tun oder nachfassen
    const wanted = this.route.snapshot.queryParamMap.get('ansicht') as ProcessView | null;
    if (wanted && this.views.some((v) => v.value === wanted)) {
      this.view.set(wanted);
      this.page.set(1);
    }
    this.load();
  }

  select(id: string) {
    this.currentId.set(id);
    this.memory.select(KEY, id);
  }

  open(id: string) {
    const process = this.processes().find((p) => p.id === id);
    if (process) void this.router.navigate(processLink(process));
  }

  searchNow() {
    clearTimeout(this.timer);
    if (this.q.trim() !== this.shownQuery()) this.filterChanged();
  }

  onSearch() {
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.filterChanged(), 300);
  }

  showView(view: ProcessView) {
    this.view.set(view);
    this.filterChanged();
  }

  filterChanged() {
    this.page.set(1);
    this.load();
  }

  refresh() {
    this.load();
  }

  go(page: number) {
    this.page.set(page);
    this.load();
  }

  private hiddenPlace(p: Process): string | null {
    const q = this.shownQuery();
    if (!q || hasHit(p.title, q, 'start')) return null;
    return p.places.find((place) => hasHit(place, q, 'start')) ?? null;
  }

  private load() {
    this.loading.set(true);
    this.error.set(null);
    const query = this.q.trim();
    const request = ++this.requestNo;
    const params: ProcessListParams = { q: query, view: this.view(), from: this.from, to: this.to, order: this.order, page: this.page() };
    const [sort, dir] = this.order.split('-') as [ProcessSort, ('asc' | 'desc')?];

    this.api.list({ q: query, view: params.view, from: params.from, to: params.to, sort, dir: dir ?? 'asc', page: params.page }).subscribe({
      next: (p) => {
        if (request !== this.requestNo) return;
        this.processes.set(p.data);
        this.shownQuery.set(query);
        this.memory.saveParams(KEY, params);
        this.page.set(p.current_page);
        this.lastPage.set(p.last_page);
        this.total.set(p.total);
        this.otherMatches.set(p.other_matches);
        this.loaded.set(true);
        this.loading.set(false);
      },
      error: (e: HttpErrorResponse) => {
        if (request !== this.requestNo) return;
        this.error.set(httpErrorText(e, 'Die Vorgänge konnten nicht geladen werden.'));
        this.loading.set(false);
      },
    });
  }
}
