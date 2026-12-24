import { Component, ElementRef, computed, effect, forwardRef, input, signal, viewChild } from '@angular/core';
import { ControlValueAccessor, NG_VALUE_ACCESSOR } from '@angular/forms';
import { EmptyDateDirective } from './empty-date.directive';

/** Teile eines Zeitpunkts "JJJJ-MM-TTTHH:MM"; auch halb ausgefüllt ("2027-05-10T" ohne Uhrzeit). */
export function momentParts(value: string): { date: string; time: string } {
  const [date = '', time = ''] = value.split('T');
  return { date, time };
}

export function isCompleteMoment(value: string): boolean {
  const { date, time } = momentParts(value);
  return date !== '' && time !== '';
}

/**
 * Zeitpunkt mit getrennten Feldern für Datum und Uhrzeit. Der Wert ist "JJJJ-MM-TTTHH:MM" (Zeit des Browsers), leer oder halb
 * ausgefüllt. Wer nur die Uhrzeit eintippt, bekommt `defaultDate` als Datum.
 */
@Component({
  selector: 'app-moment-field',
  imports: [EmptyDateDirective],
  template: `
    <label class="form-label" [for]="fieldId() + '_date'">{{ label() }} @if (required()) { <span class="text-danger">*</span> }</label>
    <div class="row g-2">
      <div class="col-7">
        <input #dateField type="date" class="form-control" [id]="fieldId() + '_date'" [disabled]="disabled()" [class.is-invalid]="!!error()"
               [class.is-missing]="missing() && !parts().date" [attr.aria-describedby]="error() ? fieldId() + '_error' : null" (input)="setDate($any($event.target).value)" (blur)="touched()" />
      </div>
      <div class="col-5">
        <input #timeField type="time" class="form-control" [id]="fieldId() + '_time'" [attr.aria-label]="label() + ', Uhrzeit'" [disabled]="disabled()" [class.is-invalid]="!!error()"
               [class.is-missing]="missing() && !parts().time" (input)="setTime($any($event.target).value)" (blur)="touched()" />
      </div>
    </div>
    @if (error()) { <div class="invalid-feedback d-block" [id]="fieldId() + '_error'">{{ error() }}</div> }
    @else if (missing() && !complete()) { <div class="missing-note">fehlt noch</div> }
    @if (hint()) { <div class="form-text">{{ hint() }}</div> }
  `,
  // Das Fehlerzeichen von Bootstrap läge über Kalender- und Uhrsymbol; Rand und Text genügen
  styles: ':host { display: block; } .is-invalid { background-image: none; padding-right: 0.75rem; }',
  providers: [{ provide: NG_VALUE_ACCESSOR, useExisting: forwardRef(() => MomentFieldComponent), multi: true }],
})
export class MomentFieldComponent implements ControlValueAccessor {
  fieldId = input.required<string>();
  label = input.required<string>();
  required = input(false);
  missing = input(false);
  hint = input('');
  error = input<string | undefined>(undefined);
  /** Datum ("JJJJ-MM-TT"), wenn nur die Uhrzeit eingetragen wird */
  defaultDate = input('');

  private dateField = viewChild.required<ElementRef<HTMLInputElement>>('dateField');
  private timeField = viewChild.required<ElementRef<HTMLInputElement>>('timeField');
  /** Von außen gesetzter Wert. Nur er wird in die Felder geschrieben: Ein halb getippter Wert ist im Browser leer und würde sonst gelöscht. */
  private written = signal<{ date: string; time: string }>({ date: '', time: '' });
  private value = signal('');
  parts = computed(() => momentParts(this.value()));
  complete = computed(() => isCompleteMoment(this.value()));
  disabled = signal(false);

  constructor() {
    effect(() => {
      const { date, time } = this.written();
      this.dateField().nativeElement.value = date;
      this.timeField().nativeElement.value = time;
    });
  }

  private changed: (v: string) => void = () => undefined;
  touched: () => void = () => undefined;

  setDate(date: string) {
    this.set(date, this.parts().time);
  }

  setTime(time: string) {
    const fill = !this.parts().date && time ? this.defaultDate() : '';
    if (fill) this.dateField().nativeElement.value = fill;
    this.set(this.parts().date || fill, time);
  }

  private set(date: string, time: string) {
    const value = date || time ? `${date}T${time}` : '';
    this.value.set(value);
    this.changed(value);
  }

  writeValue(v: string | null) {
    this.value.set(v ?? '');
    this.written.set(momentParts(v ?? ''));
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
