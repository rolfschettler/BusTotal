import { registerLocaleData } from '@angular/common';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import localeDe from '@angular/common/locales/de';
import { LOCALE_ID } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { ConfirmService } from '../../core/confirm.service';
import { TripLeg } from '../../core/trip-order.service';
import { TripLineComponent, legDifference } from './trip-line.component';

registerLocaleData(localeDe);

const leg = (id: string, over: Partial<TripLeg> = {}): TripLeg => ({
  id, kind_label: 'Hinfahrt', title: `Strecke ${id}`, date_from: '2027-05-10', date_to: '2027-05-10', vehicle: 'B-01', driver: 'Bauer', driver2: null,
  status: 'disponiert', locked: false, in_chain: true, stays_after: true, stay_editable: true, ...over,
});

describe('TripLineComponent', () => {
  const line = [leg('a'), leg('b', { driver: 'Meier', stay_editable: false }), leg('c', { stays_after: null, stay_editable: false })];

  it('nennt nur Abweichungen innerhalb derselben Einteilung', () => {
    expect(legDifference(line[1], line[0])).toBe('anderer Fahrer: Meier');
    expect(legDifference(line[2], line[0])).toBe('');
    expect(legDifference(leg('d', { in_chain: false, driver: 'Huber' }), line[0])).toBe('');
  });

  it('fragt nach und speichert, dass der Bus dazwischen nach Hause fährt', async () => {
    const ask = jasmine.createSpy().and.resolveTo(true);
    TestBed.configureTestingModule({
      imports: [TripLineComponent],
      providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([]), { provide: LOCALE_ID, useValue: 'de-DE' }, { provide: ConfirmService, useValue: { ask } }],
    });
    const fixture = TestBed.createComponent(TripLineComponent);
    const http = TestBed.inject(HttpTestingController);
    const el: HTMLElement = fixture.nativeElement;
    fixture.componentRef.setInput('line', line);
    fixture.componentRef.setInput('currentId', 'a');
    fixture.detectChanges();
    expect(el.querySelectorAll('a').length).toBe(2);
    // Ohne Recht zum Ändern nur die Anzeige
    expect(el.querySelector('button')).toBeNull();

    fixture.componentRef.setInput('editable', true);
    fixture.detectChanges();
    let changed = 0;
    fixture.componentInstance.changed.subscribe(() => changed++);
    expect(el.querySelectorAll('button').length).toBe(1);
    el.querySelector('button')!.click();
    await fixture.whenStable();
    expect(ask.calls.mostRecent().args[0].message).toContain('nicht im Preis des Auftrags enthalten');
    const put = http.expectOne('/api/trip-orders/a/stay');
    expect(put.request.body).toEqual({ stays: false });
    put.flush({});
    expect(changed).toBe(1);
    http.verify();
  });
});
