import { OLD_FLOW } from '../../core/rebuild';
import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router, RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { httpErrorText } from '../../core/http-error';
import { JOURNEY_VIEWS, JourneyRow, JourneyService, JourneyView } from '../../core/journey.service';
import { ListMemory } from '../../core/list-memory.service';
import { CustomerNameComponent } from '../../shared/customer-name.component';
import { HighlightComponent } from '../../shared/highlight.component';
import { RevealCurrentDirective } from '../../shared/reveal-current.directive';
import { ListSearchDirective, RowNavDirective } from '../../shared/row-nav.directive';
import { formatAmount } from '../documents/document-calc';
import { doneText, nextStep, waitText } from '../documents/process-row';
import { isOver } from './journey-step';

const KEY = 'reisen';
type JourneyListParams = { q: string; view?: JourneyView; page: number };

/** Leertext je Ansicht (ohne Suche). */
const EMPTY_TEXTS: Record<JourneyView, string> = {
  laufende: 'Keine laufende Reise.',
  abgeschlossen: 'Noch keine abgeschlossene Reise. Eine Reise ist abgeschlossen, wenn sie vorbei und ihre Rechnung bezahlt ist.',
  abgesagt: 'Keine abgesagte Reise.',
  alle: 'Noch keine Reise.',
};

const STAGE_LABELS: Record<string, string> = {
  angebot: 'Angebot',
  auftragsbestaetigung: 'Auftrag bestätigt',
  rechnung: 'Rechnung',
};
const DRAFT_LABELS: Record<string, string> = { angebot: 'Angebot (Entwurf)', auftragsbestaetigung: 'Auftrag (Entwurf)', rechnung: 'Rechnung (Entwurf)' };

/** Der Stand einer Reise in Worten: der weitestgehende festgeschriebene Beleg, ein Entwurf nur, solange es sonst nichts gibt. */
export function stageLabel(j: { stage: string | null; stage_draft?: boolean }): string {
  return (j.stage_draft ? DRAFT_LABELS : STAGE_LABELS)[j.stage ?? ''] ?? '';
}

/**
 * Reisen nach dem Tabellen-Muster (docs/ClaudeCodePatterns/TableViewPattern.md). Der SERVER sucht und blättert.
 * Abweichung vom Muster wie bei den Belegen: feste Reihenfolge (neueste zuerst), keine sortierbaren Spaltenköpfe.
 * Eine Reise wird von Hand geplant („Neue Reise planen“, nur Admin und Disponent) oder entsteht mit dem Kurzweg „Angebot erstellen“.
 */
@Component({
  selector: 'app-journey-list',
  imports: [DatePipe, FormsModule, RouterLink, CustomerNameComponent, HighlightComponent, RowNavDirective, ListSearchDirective, RevealCurrentDirective],
  templateUrl: './journey-list.component.html',
  host: { class: 'list-page' },
})
export class JourneyListComponent implements OnInit {
  private api = inject(JourneyService);
  private router = inject(Router);
  private memory = inject(ListMemory);
  private auth = inject(AuthService);

  /** Reisen planen dürfen Admin und Disponent (der Server prüft es ebenfalls). */
  canPlan = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  /** Nach der Fahrt gibt es nichts mehr zu planen. Nach Rechnung oder Rückerfassung käme eine neue Strecke weder in den Auftrag noch in den Fahrtauftrag (JourneyPlanner::lock) */
  readonly oldFlow = OLD_FLOW;

  canAddSection(j: JourneyRow): boolean {
    return !j.process.fixed_price && j.state === 'laufend' && j.sections_count > 0 && !isOver(j)
      && !j.process.documents.some((d) => !d.cancelled && (d.type === 'rechnung' || (d.type === 'auftragsbestaetigung' && d.status === 'festgeschrieben')))
      && !j.process.trip_orders.some((o) => o.status === 'erledigt' && !o.cancelled);
  }

  q = '';
  view = signal<JourneyView>('laufende');
  /** Treffer der Suche, die in der gewählten Ansicht nicht zu sehen sind */
  otherMatches = signal(0);
  readonly views = JOURNEY_VIEWS;
  readonly emptyTexts = EMPTY_TEXTS;
  page = signal(1);
  lastPage = signal(1);
  total = signal(0);
  rows = signal<JourneyRow[]>([]);
  /** Je Reise: nächster Schritt nach den Rechten und Hinweise zum Nachfassen, wie in der Vorgangsliste */
  steps = computed(() => {
    const rights = { plan: this.canPlan(), book: ['admin', 'buchhaltung'].includes(this.auth.user()?.role ?? '') };
    const today = new Date().toLocaleDateString('sv-SE');
    return new Map(this.rows().map((j) => [j.id, {
      next: nextStep(j.process, rights, today),
      done: doneText(j.process, today),
      wait: waitText(j.process),
      follow: j.process.attention.follow_up.map((f) => ({ text: f.text, danger: f.kind === 'zahlung' })),
    }]));
  });
  currentId = signal<string | null>(this.memory.current(KEY));
  loaded = signal(false);
  loading = signal(false);
  error = signal<string | null>(null);
  /** Der Suchbegriff, zu dem die angezeigte Liste gehört (Grundlage der Markierung) */
  shownQuery = signal('');

  readonly amount = formatAmount;
  readonly stageLabel = stageLabel;

  private requestNo = 0;
  private timer?: ReturnType<typeof setTimeout>;

  ngOnInit() {
    const saved = this.memory.params<JourneyListParams>(KEY);
    this.q = saved?.q ?? '';
    this.view.set(saved?.view ?? 'laufende');
    this.page.set(saved?.page ?? 1);
    this.load();
  }

  showView(view: JourneyView) {
    this.view.set(view);
    this.page.set(1);
    this.load();
  }

  select(id: string) {
    this.currentId.set(id);
    this.memory.select(KEY, id);
  }

  open(id: string) {
    void this.router.navigate(['/reisen', id]);
  }

  /** Enter in der Suche, bevor die Verzögerung abgelaufen ist: sofort suchen. */
  searchNow() {
    clearTimeout(this.timer);
    if (this.q.trim() !== this.shownQuery()) this.filterChanged();
  }

  onSearch() {
    clearTimeout(this.timer);
    this.timer = setTimeout(() => this.filterChanged(), 300);
  }

  filterChanged() {
    this.page.set(1);
    this.load();
  }

  refresh() {
    this.load();
  }

  go(p: number) {
    this.page.set(p);
    this.load();
  }

  private load() {
    this.loading.set(true);
    this.error.set(null);
    const query = this.q.trim();
    const request = ++this.requestNo;
    const view = this.view();
    this.api.list(query, this.page(), view).subscribe({
      next: (p) => {
        if (request !== this.requestNo) return;
        this.page.set(p.current_page);
        this.rows.set(p.data);
        this.shownQuery.set(query);
        this.otherMatches.set(p.other_matches);
        this.memory.saveParams(KEY, { q: query, view, page: this.page() } satisfies JourneyListParams);
        this.lastPage.set(p.last_page);
        this.total.set(p.total);
        this.loaded.set(true);
        this.loading.set(false);
      },
      error: (e: HttpErrorResponse) => {
        if (request !== this.requestNo) return;
        this.error.set(httpErrorText(e, 'Die Reisen konnten nicht geladen werden.'));
        this.loading.set(false);
      },
    });
  }
}
