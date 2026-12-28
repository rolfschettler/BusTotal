import { FormControl, Validators } from '@angular/forms';
import { controlErrorText, errorKeys } from './form-errors.directive';

describe('Fehler im Formular', () => {
  it('ordnet Felder dem Namen des Servers zu', () => {
    expect(errorKeys(['legs', '0', 'times', '2', 'km'], { id: 'km2', dataset: {} })).toEqual(['legs.0.times.2.km', 'km2']);
    expect(errorKeys(['legs', '0', 'from'], { id: '', dataset: { field: 'legs.0.date_from' } })).toEqual(['legs.0.date_from', 'legs.0.from']);
    expect(errorKeys([], { id: 'depot_place', dataset: {} })).toEqual(['depot_place']);
  });

  it('nennt den Grund', () => {
    expect(controlErrorText(new FormControl('', Validators.required))).toBe('Bitte ausfüllen.');
    expect(controlErrorText(new FormControl(400, Validators.max(300)))).toBe('Bitte höchstens 300 eingeben.');
  });
});
