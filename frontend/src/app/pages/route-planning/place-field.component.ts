import { HttpErrorResponse } from '@angular/common/http';
import { Component, ElementRef, Injector, afterNextRender, computed, inject, input, output, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { httpErrorText } from '../../core/http-error';
import { GeoHit, RouteService } from '../../core/route.service';
import { HelpLinkComponent } from '../../help/help-link.component';

/**
 * Ein Ortsfeld: einfacher Text, keine Vorschläge beim Tippen. Gesucht wird erst beim Berechnen (eine Anfrage je
 * geändertem Feld); das schont das Tageskontingent der Ortssuche. Der Text bleibt, wie er eingegeben wurde. Welcher Ort
 * dafür gefunden wurde, steht danach unter dem Feld ("Verwendet: …").
 *
 * Die Taste „Ort suchen“ neben dem Feld (oder Enter) zeigt die Treffer des Ortsdienstes zur Auswahl. So wählt man gleich den
 * richtigen Ort, statt sich auf den ersten Treffer zu verlassen (bei einem Dorf oft der Mittelpunkt der Gemeinde, der im Wald liegen
 * kann). Bedienung ohne Maus: Enter zeigt die Treffer, Pfeiltasten und Enter wählen, danach steht der Cursor im nächsten Ortsfeld.
 * Gilt für den Text schon ein Ort, berechnet Enter die Strecke. Die Anfrage geht erst bei Enter oder Klick hinaus.
 *
 *   <app-place-field label="Von" inputId="von" [text]="textOf(start())" [note]="usedFor(start())" [current]="coordsOf(start())"
 *                    (textChange)="setText(start().key, $event)" (pick)="choosePlace(start().key, $event)" (enter)="calculate()" />
 */
@Component({
  selector: 'app-place-field',
  imports: [FormsModule, HelpLinkComponent],
  template: `
    <label class="form-label" [class.fw-semibold]="emphasis()" [for]="inputId()">{{ label() }}</label>
    <div class="d-flex gap-2">
      <input [id]="inputId()" type="text" class="form-control" [class.form-control-lg]="emphasis()" autocomplete="off" [placeholder]="placeholder()" [class.is-invalid]="!!problem()"
             data-place-input [ngModel]="text()" (ngModelChange)="onText($event)" (keydown.enter)="onEnter($event)" (keydown.arrowdown)="intoHits($event)" />
      <button type="button" class="btn btn-outline-secondary flex-shrink-0 text-nowrap place-search" [disabled]="!searchable()" [attr.aria-expanded]="open()"
              title="Treffer zeigen und den richtigen Ort wählen (Enter)" (click)="toggle()">
        <i class="bi bi-search me-1" aria-hidden="true"></i>Ort suchen
      </button>
    </div>
    @if (problem()) {
      <div class="invalid-feedback d-block"><i class="bi bi-exclamation-triangle-fill me-1" aria-hidden="true"></i>{{ problem() }}</div>
    }
    @if (note()) {
      <!-- Der gefundene Ort: gut lesbar, damit man sofort sieht, wohin die Strecke führt. Passt er offensichtlich nicht zur Eingabe,
           steht er in Warnfarbe mit Hinweis (ein „Ratetreffer“ des Dienstes, zum Beispiel ein Gebiet am anderen Ende der Welt). -->
      <div class="d-flex gap-2 align-items-start mt-1 small" [class.rounded]="!plausible()" [class.p-2]="!plausible()"
           [class.bg-warning-subtle]="!plausible()" role="status">
        <i class="bi flex-shrink-0 mt-1" [class.bi-geo-alt-fill]="plausible()" [class.text-success]="plausible()"
           [class.bi-exclamation-triangle-fill]="!plausible()" [class.text-warning-emphasis]="!plausible()" aria-hidden="true"></i>
        <div>
          <span class="fw-semibold">Gefundener Ort:</span> {{ note() }}
          @if (!plausible()) {
            <div class="small">Bitte prüfen: Passt dieser Ort zu Ihrer Eingabe? Wenn nicht, schreiben Sie ihn genauer oder wählen Sie ihn mit „Ort suchen“.</div>
          }
        </div>
      </div>
    } @else if (hint()) {
      <div class="form-text">{{ hint() }}</div>
    }
    @if (open()) {
      <!-- Andere Suche: Kennt der Dienst die Adresse nicht, hilft oft ein Orientierungspunkt („Sattendorf Bahnhof“, „… Ossiacher See“) -->
      <div class="input-group input-group-sm mt-1">
        <input type="text" class="form-control" autocomplete="off" aria-label="Suchtext für die Auswahl" [value]="query()"
               (input)="query.set($any($event.target).value)" (keydown.enter)="searchAgain()" />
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
                    [class.active]="isCurrent(h)" [attr.aria-selected]="isCurrent(h)" (click)="choose(h)">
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
  host: { '(keydown.escape)': 'close($event)' },
})
export class PlaceFieldComponent {
  private api = inject(RouteService);
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private injector = inject(Injector);

  label = input.required<string>();
  inputId = input.required<string>();
  hint = input('');
  /** Von und Nach: Beschriftung fett, Feld größer (Start und Ziel der Fahrt sollen auffallen). */
  emphasis = input(false);
  /** Welcher Ort für den Text verwendet wird (steht nach dem Berechnen unter dem Feld) */
  note = input('');
  placeholder = input('Ort oder Adresse');
  text = input('');
  /** Fehlertext, wenn zu dem Text kein Ort gefunden wurde (das Feld wird dann rot markiert). */
  problem = input('');
  /** Lage des Ortes, der gerade für das Feld gilt (null: noch keiner gefunden). Dann berechnet Enter die Strecke. */
  current = input<{ lat: number; lon: number } | null>(null);

  /**
   * Passt der gefundene Ort offensichtlich zur Eingabe? Ja, wenn ein Wort des gefundenen Ortsnamens (vor dem ersten Komma, ab drei
   * Buchstaben) auch in der Eingabe vorkommt. „Irrawaddy, Myanmar“ zu „Senden-Ay“ besteht nicht, „Germanenstraße 4, Senden“ schon.
   */
  plausible = computed(() => {
    const found = this.note();
    if (!found) return true;
    const typed = this.text().toLowerCase();
    const words = found.split(',')[0].toLowerCase().split(/[\s\-/()]+/).filter((w) => w.length >= 3);
    return words.length === 0 || words.some((w) => typed.includes(w));
  });

  /** Gesucht werden kann ab zwei Zeichen. */
  searchable = computed(() => this.text().trim().length >= 2);

  textChange = output<string>();
  /** Ein Treffer aus der Auswahl wurde gewählt. */
  pick = output<GeoHit>();
  /** Enter im Feld, wenn schon ein Ort gilt (oder das Feld leer ist): die Seite berechnet. */
  enter = output<void>();

  open = signal(false);
  /** Suchtext in der Auswahl; beim Öffnen der Text des Feldes */
  query = signal('');
  loading = signal(false);
  error = signal<string | null>(null);
  hits = signal<GeoHit[]>([]);

  onText(value: string) {
    // Anderer Text: die Treffer gehören zum alten Text
    this.open.set(false);
    this.textChange.emit(value);
  }

  toggle() {
    if (this.open()) {
      this.open.set(false);
      return;
    }
    this.open.set(true);
    this.query.set(this.text().trim());
    this.focusPending = true;
    this.search();
  }

  onEnter(event: Event) {
    if ((event as KeyboardEvent).repeat) return;
    if (this.open()) {
      this.intoHits(event);
    } else if (this.searchable() && !this.current()) {
      event.preventDefault();
      this.toggle();
    } else {
      this.enter.emit();
    }
  }

  /** Aus dem Feld in die offene Trefferliste */
  intoHits(event: Event) {
    if (!this.open()) return;
    event.preventDefault();
    this.focusPending = true;
    this.focusHit();
  }

  searchAgain() {
    this.focusPending = true;
    this.search();
  }

  /** Pfeiltasten in der Trefferliste */
  move(event: Event, step: number) {
    event.preventDefault();
    const options = this.options();
    const at = options.indexOf(event.target as HTMLElement);
    options[Math.min(Math.max(at + step, 0), options.length - 1)]?.focus();
  }

  close(event: Event) {
    if (!this.open()) return;
    event.preventDefault();
    event.stopPropagation();
    this.open.set(false);
    this.ownInput()?.focus();
  }

  /** Nach dem Öffnen steht der Cursor auf dem geltenden oder ersten Treffer, sobald er da ist. */
  private focusPending = false;

  private focusHit() {
    afterNextRender(
      () => {
        // Nie den Cursor wegholen, wenn der Benutzer inzwischen woanders arbeitet
        if (!this.focusPending || !this.open() || !this.host.nativeElement.contains(document.activeElement)) return;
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

  private ownInput(): HTMLInputElement | null {
    return this.host.nativeElement.querySelector<HTMLInputElement>('[data-place-input]');
  }

  /** Die Suche, zu der die angezeigten Treffer gehören: Dieselbe Suche wird nicht noch einmal angefragt (Öffnen, Schließen, Öffnen). */
  private loadedQuery = '';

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

  isCurrent(h: GeoHit): boolean {
    const c = this.current();
    return !!c && Math.abs(c.lat - h.lat) < 1e-4 && Math.abs(c.lon - h.lon) < 1e-4;
  }

  choose(h: GeoHit) {
    this.open.set(false);
    this.pick.emit(h);
    // Weiter zum nächsten Ortsfeld; im letzten bleibt der Cursor, dort berechnet Enter die Strecke.
    const own = this.ownInput();
    const all = Array.from(document.querySelectorAll<HTMLInputElement>('[data-place-input]'));
    ((own && all[all.indexOf(own) + 1]) || own)?.focus();
  }
}
