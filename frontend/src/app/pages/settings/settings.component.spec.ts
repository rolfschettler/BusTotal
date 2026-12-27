import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { GeoHit } from '../../core/route.service';
import { SettingsComponent } from './settings.component';

describe('Einstellungen: Betriebshof mit mehrdeutiger Adresse', () => {
  it('zeigt die Treffer zur Wahl und speichert mit dem gewählten', () => {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
    const http = TestBed.inject(HttpTestingController);
    const c = TestBed.createComponent(SettingsComponent).componentInstance;
    const hit: GeoHit = { label: 'Hauptstraße, Ansbach, BY, Deutschland', lat: 49.316, lon: 10.6229, postal_code: null, city: 'Ansbach', country: 'DEU' };
    c.newDepot = { name: 'Hof', address: 'Hauptstraße 999, 91522 Ansbach' };

    c.addDepot();
    http.expectOne((r) => r.method === 'POST' && r.url === '/api/depots').flush(
      { message: 'Die Hausnummer ist nicht bekannt.', reason: 'ambiguous_place', place_match: { status: 'ambiguous', place: null, options: [hit], reason: 'house_number', message: '' } },
      { status: 422, statusText: 'Unprocessable' },
    );
    expect(c.newDepotError()).toBe('Die Hausnummer ist nicht bekannt.');
    expect(c.newDepotChoices()).toEqual({ query: 'Hauptstraße 999, 91522 Ansbach', hits: [hit], focus: true });

    c.addDepot({ hit, query: 'Hauptstraße 999, 91522 Ansbach' });
    const body = http.expectOne((r) => r.method === 'POST' && r.url === '/api/depots').request.body;
    expect(body).toEqual({ name: 'Hof', address: 'Hauptstraße 999, 91522 Ansbach', place_choice: { query: 'Hauptstraße 999, 91522 Ansbach', lat: 49.316, lon: 10.6229 } });
    expect(c.newDepotChoices()).toBeNull();
  });
});
