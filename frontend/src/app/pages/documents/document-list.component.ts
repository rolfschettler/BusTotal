import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { httpErrorText } from '../../core/http-error';
import { BusDocument, DocumentService, DocumentTypeInfo } from '../../core/document.service';
import { hasHit } from '../../shared/highlight';
import { CustomerService } from '../../core/customer.service';
import { PrintPreviewService } from '../../core/print-preview.service';
import { CustomerNameComponent } from '../../shared/customer-name.component';
import { HighlightComponent } from '../../shared/highlight.component';
import { ListSearchDirective, RowNavDirective } from '../../shared/row-nav.directive';
import { RevealCurrentDirective } from '../../shared/reveal-current.directive';
import { ListMemory } from '../../core/list-memory.service';
import { formatAmount } from './document-calc';
import { DocumentsViewSwitchComponent } from './documents-view-switch.component';

const KEY = 'belege';

/** Der gewählte Kunde, dessen Belege die Liste zeigt (Auswahl wie im Belegformular). */
interface PickedCustomer {
  id: string; display_name: string; customer_number: string;
  company_name?: string | null; first_name?: string | null; last_name?: string | null; postal_code?: string | null; city?: string | null;
  archived?: boolean;
}
type DocListParams = {
  q: string; customer: PickedCustomer | null; type: string; status: string; page: number; sortCol: string; sortDir: 'asc' | 'desc';
};

/**
 * Belegliste nach dem Tabellen-Muster (docs/ClaudeCodePatterns/TableViewPattern.md). Der SERVER filtert und blättert.
 */
@Component({
  selector: 'app-document-list',
  imports: [DatePipe, FormsModule, RouterLink, CustomerNameComponent, HighlightComponent, RowNavDirective, ListSearchDirective, RevealCurrentDirective, DocumentsViewSwitchComponent],
  templateUrl: './document-list.component.html',
  host: { class: 'list-page' },
})
export class DocumentListComponent implements OnInit {
  private api = inject(DocumentService);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  private memory = inject(ListMemory);
  private printPreview = inject(PrintPreviewService);
  private customers = inject(CustomerService);

  q = '';
  /** Kundensuche, getrennt von der Tabelle: erst Trefferliste, dann Auswahl, dann nur noch dessen Belege. */
  customer = signal<PickedCustomer | null>(null);
  customerQuery = signal('');
  customerHits = signal<PickedCustomer[]>([]);
  private customerTimer?: ReturnType<typeof setTimeout>;
  type = '';
  status = '';
  sortCol = signal('date');
  sortDir = signal<'asc' | 'desc'>('desc');

  page = signal(1);
  lastPage = signal(1);
  total = signal(0);

  rows = signal<BusDocument[]>([]);
  types = signal<DocumentTypeInfo[]>([]);
  currentId = signal<string | null>(this.memory.current(KEY));
  loaded = signal(false);
  loading = signal(false);
  error = signal<string | null>(null);
  /** Der Suchbegriff, zu dem die angezeigte Liste gehört (Grundlage der Markierung) */
  shownQuery = signal('');

  readonly amount = formatAmount;

  private locate: string | null = null;
  private requestNo = 0;
  private timer?: ReturnType<typeof setTimeout>;

  ngOnInit() {
    // Rücksprung aus einem Beleg: Seite und Filter wie vorher (siehe ListMemory). Eine Suche von außen (?q=) hat Vorrang.
    const fromUrl = this.route.snapshot.queryParamMap.get('q');
    const saved = fromUrl === null ? this.memory.params<DocListParams>(KEY) : null;
    this.q = fromUrl ?? saved?.q ?? '';
    this.customer.set(saved?.customer ?? null);
    this.type = saved?.type ?? '';
    this.status = saved?.status ?? '';
    this.sortCol.set(saved?.sortCol ?? 'date');
    this.sortDir.set(saved?.sortDir ?? 'desc');
    this.page.set(saved?.page ?? 1);
    this.locate = this.currentId();
    this.api.types().subscribe((t) => this.types.set(t));

    // „Belege anzeigen“ auf der Kundenseite (?kunde=…): alle Belege dieses Kunden, ohne die gemerkten Filter.
    const customerId = this.route.snapshot.queryParamMap.get('kunde');
    if (!customerId) {
      this.load();
      return;
    }
    this.q = this.type = this.status = '';
    this.page.set(1);
    this.locate = null;
    this.customers.get(customerId).subscribe({
      next: (c) =>
        this.pickCustomer({
          id: c.id, display_name: c.display_name, customer_number: c.customer_number, company_name: c.company_name,
          first_name: c.first_name, last_name: c.last_name, postal_code: c.postal_code, city: c.city, archived: !!c.deleted_at,
        }),
      error: () => {
        this.customer.set(null);
        this.load();
      },
    });
  }

  onCustomerSearch(q: string) {
    this.customerQuery.set(q);
    clearTimeout(this.customerTimer);
    if (q.trim().length < 2) {
      this.customerHits.set([]);
      return;
    }
    this.customerTimer = setTimeout(() => {
      this.customers.list({ q: q.trim(), type: '', archived: false, withArchived: true, page: 1, sort: 'name', dir: 'asc' }).subscribe((p) =>
        this.customerHits.set(p.data.slice(0, 8).map((c) => ({
          id: c.id, display_name: c.display_name, customer_number: c.customer_number, company_name: c.company_name,
          first_name: c.first_name, last_name: c.last_name, postal_code: c.postal_code, city: c.city, archived: !!c.deleted_at,
        }))),
      );
    }, 300);
  }

  pickCustomer(c: PickedCustomer) {
    this.customer.set(c);
    this.customerQuery.set('');
    this.customerHits.set([]);
    this.filterChanged();
  }

  clearCustomer() {
    this.customer.set(null);
    this.filterChanged();
  }

  select(id: string) {
    this.currentId.set(id);
    this.memory.select(KEY, id);
  }

  open(id: string) {
    void this.router.navigate(['/belege', id]);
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

  /** Druckvorschau (Aktionsspalte). Laden, Fehler und Drucken übernimmt die Vorschau (PrintPreviewService). */
  openPdf(d: BusDocument) {
    this.printPreview.open({
      title: `${this.typeLabel(d.type)} ${d.number ?? '(Entwurf)'}`,
      filename: `${d.number ?? 'Entwurf'}.pdf`,
      load: () => this.api.pdf(d.id),
    });
  }

  /**
   * Klick auf einen Spaltenkopf: neue Spalte zuerst absteigend bei Datum und Betrag (neueste/größte zuerst), sonst aufsteigend;
   * dieselbe Spalte wechselt die Richtung.
   */
  sort(col: string) {
    if (this.sortCol() === col) {
      this.sortDir.update((d) => (d === 'asc' ? 'desc' : 'asc'));
    } else {
      this.sortCol.set(col);
      this.sortDir.set(col === 'date' || col === 'gross' ? 'desc' : 'asc');
    }
    this.filterChanged();
  }

  sortIcon(col: string): string {
    if (!this.isSorted(col)) return 'bi-chevron-expand';
    return this.sortDir() === 'asc' ? 'bi-chevron-up' : 'bi-chevron-down';
  }

  ariaSort(col: string): 'ascending' | 'descending' | 'none' {
    if (!this.isSorted(col)) return 'none';
    return this.sortDir() === 'asc' ? 'ascending' : 'descending';
  }

  isSorted(col: string): boolean {
    return this.sortCol() === col;
  }

  typeLabel(value: string) {
    return this.types().find((t) => t.value === value)?.label ?? value;
  }

  /** Die Liste zeigt immer den aktuellen Kundenstamm; der beim Festschreiben kopierte Empfänger gilt nur für das PDF des Belegs. */
  recipientName(d: BusDocument): string {
    return d.customer?.display_name ?? d.recipient?.name ?? '';
  }

  /** Treffer in Feldern, die die Liste nicht zeigt (hier: die Kundennummer). */
  hiddenHits(d: BusDocument): { label: string; value: string }[] {
    const q = this.shownQuery();
    const nr = d.customer?.customer_number;
    return q && nr && hasHit(nr, q, 'start') ? [{ label: 'Kundennr.', value: nr }] : [];
  }

  private load() {
    this.loading.set(true);
    this.error.set(null);
    const query = this.q.trim();
    const request = ++this.requestNo;

    // Beim ersten Laden fragt die Liste nach der Seite, auf der die aktuelle Zeile steht (Rücksprung aus einem Beleg, auch aus
    // einem Folgebeleg, der erst jetzt in die Liste kam). Danach blättert wieder der Nutzer.
    const locate = this.locate;
    this.api.list({ q: query, customerId: this.customer()?.id ?? '', type: this.type, status: this.status, page: this.page(), sort: this.sortCol(), dir: this.sortDir(), locate }).subscribe({
      next: (p) => {
        if (request !== this.requestNo) return;
        this.locate = null;
        this.page.set(p.current_page);
        this.rows.set(p.data);
        this.shownQuery.set(query);
        this.memory.saveParams(KEY, { q: query, customer: this.customer(), type: this.type, status: this.status, page: this.page(), sortCol: this.sortCol(), sortDir: this.sortDir() } satisfies DocListParams);
        this.lastPage.set(p.last_page);
        this.total.set(p.total);
        this.loaded.set(true);
        this.loading.set(false);
      },
      error: (e: HttpErrorResponse) => {
        if (request !== this.requestNo) return;
        this.error.set(httpErrorText(e, 'Belege konnten nicht geladen werden.'));
        this.loading.set(false);
      },
    });
  }
}
