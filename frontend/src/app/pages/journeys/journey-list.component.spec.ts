import { registerLocaleData } from '@angular/common';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import localeDe from '@angular/common/locales/de';
import { LOCALE_ID, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { JourneyListComponent } from './journey-list.component';

registerLocaleData(localeDe);

describe('Reisenliste', () => {
  const links = (role: string) => {
    TestBed.resetTestingModule();
    TestBed.configureTestingModule({
      imports: [JourneyListComponent],
      providers: [
        provideHttpClient(), provideHttpClientTesting(), provideRouter([]), { provide: LOCALE_ID, useValue: 'de-DE' },
        { provide: AuthService, useValue: { user: signal({ role }), isLoggedIn: () => true } },
      ],
    });
    const f = TestBed.createComponent(JourneyListComponent);
    f.detectChanges();
    const row = (id: string, state: string) => ({ id, title: id, state, sections_count: 2, document_count: 0, customer: null, date_from: null, date_to: null, stage: null, amount: null,
      process: { id, kind: 'journey', state, sections_count: 2, documents: [], trip_orders: [], attention: { todo: [], follow_up: [] } } });
    TestBed.inject(HttpTestingController).expectOne((r) => r.url === '/api/journeys').flush({ data: [row('j1', 'laufend'), row('j2', 'abgesagt')], current_page: 1, last_page: 1, total: 2, other_matches: 0 });
    f.detectChanges();
    return Array.from((f.nativeElement as HTMLElement).querySelectorAll('tbody a.btn')).map((a) => [a.textContent, a.getAttribute('href')]);
  };

  it('bietet bei laufenden Reisen den nächsten Schritt und „Weitere Strecke“ an, der Buchhaltung nicht', () => {
    expect(links('disponent')).toEqual([['Angebot erstellen', '/reisen/j1'], ['Weitere Strecke', '/streckenplanung?journey=j1']]);
    expect(links('buchhaltung')).toEqual([]);
  });
});
