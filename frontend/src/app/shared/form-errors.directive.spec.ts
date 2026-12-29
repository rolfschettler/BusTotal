import { Component, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { FormControl, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { FormErrorsDirective, controlErrorText, errorKeys } from './form-errors.directive';

@Component({
  imports: [ReactiveFormsModule, FormErrorsDirective],
  template: `<form [formGroup]="form" [(appFormErrors)]="errors"><input id="a" formControlName="a" /><input id="b" formControlName="b" /></form>`,
})
class HostComponent {
  form = new FormGroup({ a: new FormControl(''), b: new FormControl('') });
  errors = signal<Record<string, string>>({});
}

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

  it('springt zum ersten Fehler, aber nie beim Tippen zum nächsten', async () => {
    const fixture = TestBed.createComponent(HostComponent);
    document.body.appendChild(fixture.nativeElement);
    const settle = async () => {
      fixture.detectChanges();
      await new Promise((done) => setTimeout(done, 20));
    };
    const [a, b] = Array.from((fixture.nativeElement as HTMLElement).querySelectorAll('input'));
    const jumpA = spyOn(a, 'scrollIntoView');
    const jumpB = spyOn(b, 'scrollIntoView');
    fixture.detectChanges();

    fixture.componentInstance.errors.set({ a: 'Bitte eintragen.', b: 'Bitte eintragen.' });
    await settle();
    expect(jumpA).toHaveBeenCalledTimes(1);

    a.value = '1';
    a.dispatchEvent(new Event('input', { bubbles: true }));
    await settle();
    expect(a.classList).not.toContain('is-invalid');
    expect(b.classList).toContain('is-invalid');
    expect(jumpB).not.toHaveBeenCalled();

    // Erneutes Speichern mit demselben Fehler springt wieder
    fixture.componentInstance.errors.set({ b: 'Bitte eintragen.' });
    await settle();
    expect(jumpB).toHaveBeenCalledTimes(1);
    fixture.nativeElement.remove();
  });
});
