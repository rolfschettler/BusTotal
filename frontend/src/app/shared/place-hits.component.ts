import { HttpErrorResponse } from '@angular/common/http';
import { Component, ElementRef, Injector, afterNextRender, effect, inject, input, output, signal, untracked } from '@angular/core';
import { httpErrorText } from '../core/http-error';
import { GeoHit, RouteService } from '../core/route.service';
import { HelpLinkComponent } from '../help/help-link.component';

/** Schon geladene Treffer zu einem mehrdeutigen Text: Sie erscheinen ohne neue Anfrage. */
export interface PlaceChoices {
  query: string;
  hits: GeoHit[];
  /** Cursor auf den ersten Treffer setzen (nur beim ersten mehrdeutigen Feld) */
  focus: boolean;
}

/** Ein gewählter Treffer mit dem Suchtext, zu dem er gehört. */
export interface PickedPlace {
  hit: GeoHit;
  query: string;
}

/**
 * Trefferliste der Ortssuche mit kleinem Suchfeld: im Ortsfeld der Streckenplanung und beim Betriebshof (Einstellungen). Die Liste merkt
 * sich ihre Treffer, solange die Seite offen ist, und fragt dieselbe Suche nicht noch einmal an.
 *
 *   <app-place-hits label="Von" [open]="open()" [choices]="choices()" [current]="current()" (pick)="choose($event)" />
 */
@Component({
  selector: 'app-place-hits',
  imports: [HelpLinkComponent],
  template: `
    @if (open()) {
      <!-- Andere Suche: Kennt der Dienst die Adresse nicht, hilft oft ein Orientierungspunkt („Sattendorf Bahnhof“, „… Ossiacher See“) -->
      <div class="input-group input-group-sm mt-1">
        <input type="text" class="form-control" autocomplete="off" aria-label="Suchtext für die Auswahl" [value]="query()"
               (input)="query.set($any($event.target).value)" (keydown.enter)="$event.preventDefault(); searchAgain()" />
        <button type="button" class="btn btn-outline-secondary" (click)="searchAgain()">Suchen</button>
      </div>
      <div class="form-text">
        Den richtigen Ort anklicken (oder Pfeiltasten und Enter). Nicht dabei? Oben anders suchen, zum Beispiel mit einem Bahnhof in der Nähe. Der Name im Feld bleibt Ihr Text.
        <app-help-link topic="strecken" anchor="ort-waehlen" label="Ort wählen" />
      </div>
      <div class="list-group mt-1 place-hits" role="listbox" [attr.aria-label]="'Treffer für ' + label()" (keydown.arrowdown)="move($event, 1)" (keydown.arrowup)="move($event, -1)">
        @if (loading()) {
          <div class="list-group-item small text-body-secondary"><span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span>Treffer werden gesucht …</div>
        } @else if (error()) {
          <div class="list-group-item small text-danger">{{ error() }}</div>
        } @else {
          @for (h of hits(); track $index) {
            <button type="button" class="list-group-item list-group-item-action py-1 small d-flex gap-2 align-items-start" role="option"
                    [class.active]="isCurrent(h)" [attr.aria-selected]="isCurrent(h)" (click)="pick.emit({ hit: h, query: shownQuery })">
              <i class="bi flex-shrink-0" [class.bi-check-lg]="isCurrent(h)" [class.bi-geo-alt]="!isCurrent(h)" aria-hidden="true"></i>
              <span>{{ h.label }}</span>
            </button>
          } @empty {
            <div class="list-group-item small text-body-secondary">Keine Treffer. Schreiben Sie den Ort genauer, zum Beispiel mit Postleitzahl.</div>
          }
        }
      </div>
    }
  `,
})
export class PlaceHitsComponent {
  private api = inject(RouteService);
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private injector = inject(Injector);

  label = input.required<string>();
  open = input(false);
  choices = input<PlaceChoices | null>(null);
  /** Lage des Ortes, der gerade gilt (bekommt das Häkchen) */
  current = input<{ lat: number; lon: number } | null>(null);
  pick = output<PickedPlace>();

  /** Suchtext in der Auswahl; beim Öffnen der Text des Feldes */
  query = signal('');
  loading = signal(false);
  error = signal<string | null>(null);
  hits = signal<GeoHit[]>([]);

  /** Der Suchtext, zu dem die angezeigten Treffer gehören */
  shownQuery = '';
  /** Vollständig geladene Suche: Dieselbe wird nicht noch einmal angefragt (Öffnen, Schließen, Öffnen). */
  private loadedQuery = '';
  /** Nach dem Öffnen steht der Cursor auf dem geltenden oder ersten Treffer, sobald er da ist. */
  private focusPending = false;

  constructor() {
    effect(() => {
      const c = this.choices();
      if (c) untracked(() => this.preset(c));
    });
  }

  private preset(c: PlaceChoices) {
    this.query.set(c.query);
    this.hits.set(c.hits);
    this.shownQuery = c.query;
    // Hier stehen nur die passenden Treffer. „Suchen“ mit demselben Text zeigt alle.
    this.loadedQuery = '';
    this.loading.set(false);
    this.error.set(null);
    if (c.focus) this.focusHit(true);
  }

  /** Zeigt die Treffer zu einem Text (die Liste wird gerade geöffnet). */
  show(text: string) {
    this.query.set(text);
    this.searchAgain();
  }

  searchAgain() {
    this.focusPending = true;
    this.search();
  }

  search() {
    const q = this.query().trim();
    if (q.length < 2) return;
    if (q.toLowerCase() === this.loadedQuery) {
      this.loading.set(false);
      this.error.set(null);
      this.focusHit();
      return;
    }
    this.loading.set(true);
    this.error.set(null);
    this.api.geocode(q, 6).subscribe({
      next: ({ data }) => {
        this.hits.set(data);
        this.shownQuery = q;
        this.loadedQuery = q.toLowerCase();
        this.loading.set(false);
        this.focusHit();
      },
      error: (err: HttpErrorResponse) => {
        this.loading.set(false);
        this.error.set(httpErrorText(err, 'Die Treffer konnten nicht geladen werden.'));
      },
    });
  }

  /** Aus dem Feld in die Liste */
  enter() {
    this.focusPending = true;
    this.focusHit();
  }

  /** Pfeiltasten in der Trefferliste */
  move(event: Event, step: number) {
    event.preventDefault();
    const options = this.options();
    const at = options.indexOf(event.target as HTMLElement);
    options[Math.min(Math.max(at + step, 0), options.length - 1)]?.focus();
  }

  isCurrent(h: GeoHit): boolean {
    const c = this.current();
    return !!c && Math.abs(c.lat - h.lat) < 1e-4 && Math.abs(c.lon - h.lon) < 1e-4;
  }

  /** @param force auch wenn der Cursor woanders steht (die Seite hat die Liste geöffnet, nicht der Benutzer) */
  private focusHit(force = false) {
    if (force) this.focusPending = true;
    afterNextRender(
      () => {
        // Sonst nie den Cursor wegholen, wenn der Benutzer inzwischen woanders arbeitet
        const scope = this.host.nativeElement.closest('[data-place-scope]') ?? this.host.nativeElement;
        if (!this.focusPending || !this.open() || !(force || scope.contains(document.activeElement))) return;
        const options = this.options();
        const target = options.find((o) => o.getAttribute('aria-selected') === 'true') ?? options[0];
        if (!target) return;
        this.focusPending = false;
        target.focus();
      },
      { injector: this.injector },
    );
  }

  private options(): HTMLElement[] {
    return Array.from(this.host.nativeElement.querySelectorAll<HTMLElement>('[role="option"]'));
  }
}
