import { Component, ElementRef, computed, effect, inject, input, output, signal, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { GeoHit } from '../../core/route.service';
import { PlaceChoices, PlaceHitsComponent } from '../../shared/place-hits.component';

/**
 * Ein Ortsfeld: einfacher Text, keine Vorschläge beim Tippen. Gesucht wird erst beim Berechnen (eine Anfrage je
 * geändertem Feld); das schont das Tageskontingent der Ortssuche. Der Text bleibt, wie er eingegeben wurde. Welcher Ort
 * dafür gefunden wurde, steht danach unter dem Feld ("Verwendet: …").
 *
 * Die Taste „Ort suchen“ neben dem Feld (oder Enter) zeigt die Treffer des Ortsdienstes zur Auswahl. So wählt man gleich den
 * richtigen Ort, statt sich auf den ersten Treffer zu verlassen (bei einem Dorf oft der Mittelpunkt der Gemeinde, der im Wald liegen
 * kann). Bedienung ohne Maus: Enter zeigt die Treffer, Pfeiltasten und Enter wählen, danach steht der Cursor im nächsten Ortsfeld.
 * Passen beim Berechnen mehrere Orte, öffnet die Seite die Liste mit den schon geladenen Treffern (`choices`).
 * Gilt für den Text schon ein Ort, berechnet Enter die Strecke. Die Anfrage geht erst bei Enter oder Klick hinaus.
 *
 *   <app-place-field label="Von" inputId="von" [text]="textOf(start())" [note]="usedFor(start())" [current]="coordsOf(start())"
 *                    (textChange)="setText(start().key, $event)" (pick)="choosePlace(start().key, $event)" (enter)="calculate()" />
 */
@Component({
  selector: 'app-place-field',
  imports: [FormsModule, PlaceHitsComponent],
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
    <app-place-hits [label]="label()" [open]="open()" [choices]="choices()" [current]="current()" (pick)="choose($event.hit)" />
  `,
  host: { 'data-place-scope': '', '(keydown.escape)': 'close($event)' },
})
export class PlaceFieldComponent {
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private list = viewChild.required(PlaceHitsComponent);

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

  /** Treffer zur Wahl, wenn der Text mehrdeutig ist: Die Liste öffnet sich damit von selbst. */
  choices = input<PlaceChoices | null>(null);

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

  constructor() {
    effect(() => {
      if (this.choices()) this.open.set(true);
    });
  }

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
    this.list().show(this.text().trim());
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
    this.list().enter();
  }

  close(event: Event) {
    if (!this.open()) return;
    event.preventDefault();
    event.stopPropagation();
    this.open.set(false);
    this.ownInput()?.focus();
  }

  private ownInput(): HTMLInputElement | null {
    return this.host.nativeElement.querySelector<HTMLInputElement>('[data-place-input]');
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
