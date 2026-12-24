import { Component } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { FormControl, ReactiveFormsModule } from '@angular/forms';
import { MomentFieldComponent } from './moment-field.component';

@Component({ imports: [ReactiveFormsModule, MomentFieldComponent], template: '<app-moment-field fieldId="m" label="Abfahrt" defaultDate="2027-05-10" [formControl]="c" />' })
class HostComponent {
  c = new FormControl('', { nonNullable: true });
}

describe('MomentFieldComponent', () => {
  it('füllt das Datum vor, meldet Halbes und lässt sich auf denselben Wert zurücksetzen', async () => {
    const fixture = TestBed.createComponent(HostComponent);
    const c = fixture.componentInstance.c;
    const field = (id: string) => fixture.nativeElement.querySelector(id) as HTMLInputElement;
    const type = (id: string, value: string) => {
      field(id).value = value;
      field(id).dispatchEvent(new Event('input'));
      fixture.detectChanges();
    };
    fixture.detectChanges();
    type('#m_time', '08:00');
    expect([c.value, field('#m_date').value]).toEqual(['2027-05-10T08:00', '2027-05-10']);
    type('#m_time', '');
    expect([c.value, field('#m_date').value]).toEqual(['2027-05-10T', '2027-05-10']);

    c.setValue('2027-06-01T09:30');
    fixture.detectChanges();
    type('#m_time', '11:00');
    c.setValue('2027-06-01T09:30');
    fixture.detectChanges();
    expect([field('#m_date').value, field('#m_time').value]).toEqual(['2027-06-01', '09:30']);
  });
});
