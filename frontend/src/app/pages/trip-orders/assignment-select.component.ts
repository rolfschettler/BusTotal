import { Component, computed, forwardRef, input, signal } from '@angular/core';
import { ControlValueAccessor, NG_VALUE_ACCESSOR } from '@angular/forms';
import { Availability } from '../../core/trip-order.service';
import { Choice, choiceGroups, choiceNote } from './assignment-choices';

/**
 * Auswahl für Bus oder Fahrer, die schon vor dem Speichern sagt, wer im Zeitraum der Fahrt frei, belegt oder abwesend ist.
 * Genutzt im Fahrtauftrag und in der Plantafel. Das Label steht außen (`for` = fieldId).
 */
@Component({
  selector: 'app-assignment-select',
  template: `
    <select class="form-select" [id]="fieldId()" [disabled]="disabled()" [class.is-invalid]="!!error()" [class.is-suggested]="suggested() && !error()"
            [attr.aria-describedby]="note() ? fieldId() + '_note' : null" (change)="pick($any($event.target).value)" (blur)="touched()">
      <option value="" [selected]="value() === ''">{{ emptyLabel() }}</option>
      @for (g of groups(); track g.label) {
        @if (g.label) {
          <optgroup [label]="g.label">
            @for (c of g.items; track c.id) { <option [value]="c.id" [selected]="c.id === value()">{{ c.label }}</option> }
          </optgroup>
        } @else {
          @for (c of g.items; track c.id) { <option [value]="c.id" [selected]="c.id === value()">{{ c.label }}</option> }
        }
      }
    </select>
    @if (error()) { <div class="invalid-feedback">{{ error() }}</div> }
    @if (note(); as n) { <div class="missing-note" [id]="fieldId() + '_note'">{{ n }}</div> }
  `,
  styles: ':host { display: block; }',
  providers: [{ provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => AssignmentSelectComponent), multi: true }],
})
export class AssignmentSelectComponent implements ControlValueAccessor {
  fieldId = input.required<string>();
  choices = input.required<Choice[]>();
  /** null: Zeitraum unbekannt oder noch nicht geladen, dann ohne Aussage zur Belegung */
  availability = input<Record<string, Availability> | null>(null);
  current = input<Choice | null>(null);
  emptyLabel = input('– offen –');
  /** Ein Eintrag ist wahrscheinlich sinnvoll, aber keine Pflicht: gelb. Rot ist nur ein Fehler. */
  suggested = input(false);
  /** Noch nichts geändert: Dann stehen die Hinweise schon im gelben Kasten, nicht doppelt zeigen */
  unchanged = input(false);
  error = input<string | undefined>(undefined);

  value = signal('');
  disabled = signal(false);
  groups = computed(() => choiceGroups(this.choices(), this.availability(), this.current()));
  /** Bei reiner Anzeige keine Warnung zur Auswahl */
  note = computed(() => (this.disabled() || this.unchanged() ? null : choiceNote(this.value(), this.availability())));

  private changed: (v: string) => void = () => undefined;
  touched: () => void = () => undefined;

  pick(v: string) {
    this.value.set(v);
    this.changed(v);
  }

  writeValue(v: string | null) {
    this.value.set(v ?? '');
  }
  registerOnChange(fn: (v: string) => void) {
    this.changed = fn;
  }
  registerOnTouched(fn: () => void) {
    this.touched = fn;
  }
  setDisabledState(d: boolean) {
    this.disabled.set(d);
  }
}
