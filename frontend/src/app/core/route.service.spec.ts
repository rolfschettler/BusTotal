import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { GeoHit, LocateResult, RouteService, locateKey } from './route.service';

const CACHE = 'bustotal.planung.orte.v3';
const OLD_CACHES = ['bustotal.planung.orte', 'bustotal.planung.orte.v2'];

const hit = (label: string, lat = 48.1, lon = 9.79): GeoHit => ({ label, lat, lon, postal_code: null, city: null, country: 'DEU' });
const unique = (h: GeoHit) => ({ data: [h], match: { status: 'unique', place: h, options: [], reason: null, message: '' } });
const ambiguous = (...options: GeoHit[]) => ({ data: options.slice(0, 1), match: { status: 'ambiguous', place: null, options, reason: null, message: 'Mehrere Orte passen.' } });
const nothing = { data: [], match: { status: 'not_found', place: null, options: [], reason: null, message: '' } };

describe('RouteService.locate', () => {
  let api: RouteService;
  let http: HttpTestingController;

  function setup() {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    api = TestBed.inject(RouteService);
    http = TestBed.inject(HttpTestingController);
  }

  beforeEach(() => {
    localStorage.removeItem(CACHE);
    OLD_CACHES.forEach((k) => localStorage.removeItem(k));
  });
  afterEach(() => {
    http?.verify();
    localStorage.removeItem(CACHE);
    OLD_CACHES.forEach((k) => localStorage.removeItem(k));
  });

  it('gleiche Eingaben ergeben denselben Schlüssel', () => {
    expect(locateKey('  Ulm  Hbf, ')).toBe('ulm hbf');
    expect(locateKey('88400 Biberach.')).toBe('88400 biberach');
  });

  it('derselbe Text wird nur einmal gesucht, auch anders geschrieben', () => {
    setup();
    let first: LocateResult | null = null;
    api.locate('88400 Biberach').subscribe((p) => (first = p));
    http.expectOne((r) => r.url === '/api/geocode' && r.params.get('q') === '88400 Biberach' && r.params.get('limit') === '1')
      .flush(unique(hit('Biberach an der Riß, BW, Deutschland')));
    expect(first!).toEqual({ status: 'unique', place: { label: 'Biberach an der Riß, BW', lat: 48.1, lon: 9.79 } });

    let again: LocateResult | null = null;
    api.locate(' 88400  biberach ').subscribe((p) => (again = p));
    http.expectNone('/api/geocode');
    expect(again!).toEqual(first!);
  });

  it('der Zwischenspeicher überlebt das Neuladen der Seite', () => {
    localStorage.setItem(CACHE, JSON.stringify([['ulm', { label: 'Ulm', lat: 48.4, lon: 9.99, at: Date.now() }]]));
    setup();
    let p: LocateResult | null = null;
    api.locate('Ulm').subscribe((x) => (p = x));
    http.expectNone('/api/geocode');
    expect(p!).toEqual({ status: 'unique', place: { label: 'Ulm', lat: 48.4, lon: 9.99 } });
  });

  it('ein gemerkter Ort gilt sieben Tage, danach wird neu gesucht', () => {
    localStorage.setItem(CACHE, JSON.stringify([['ulm', { label: 'Ulm', lat: 48.4, lon: 9.99, at: Date.now() - 8 * 86_400_000 }]]));
    setup();
    api.locate('Ulm').subscribe();
    http.expectOne((r) => r.url === '/api/geocode').flush(unique(hit('Ulm, BW, Deutschland')));
  });

  it('mehrdeutig: liefert die Treffer zur Wahl und merkt sich nichts', () => {
    setup();
    let p: LocateResult | null = null;
    const both = [hit('Neustadt an der Weinstraße, RP'), hit('Neustadt in Holstein, SH')];
    api.locate('Neustadt').subscribe((x) => (p = x));
    http.expectOne(() => true).flush(ambiguous(...both));
    expect(p!).toEqual({ status: 'ambiguous', options: both, message: 'Mehrere Orte passen.' });
    expect(localStorage.getItem(CACHE)).toBeNull();

    api.locate('Neustadt').subscribe();
    http.expectOne(() => true).flush(ambiguous(...both));
  });

  it('gemerkte Treffer früherer Versionen (zum Beispiel Ratetreffer) werden verworfen und neu gesucht', () => {
    OLD_CACHES.forEach((k) => localStorage.setItem(k, JSON.stringify([['germanenstraße 4, 89250 senden-ay', { label: 'Irrawaddy, Myanmar', lat: 16.8, lon: 95.1 }]])));
    setup();
    api.locate('Germanenstraße 4, 89250 Senden-Ay').subscribe((p) => expect(p).toEqual({ status: 'not_found' }));
    http.expectOne((r) => r.url === '/api/geocode').flush(nothing);
    OLD_CACHES.forEach((k) => expect(localStorage.getItem(k)).toBeNull());
  });

  it('"nichts gefunden" wird nicht gemerkt', () => {
    setup();
    api.locate('Xyzzy').subscribe((p) => expect(p).toEqual({ status: 'not_found' }));
    http.expectOne(() => true).flush(nothing);
    api.locate('Xyzzy').subscribe();
    http.expectOne(() => true).flush(nothing);
  });

  it('kaputter Speicherinhalt wird ignoriert', () => {
    localStorage.setItem(CACHE, '{kaputt');
    setup();
    let p: LocateResult | undefined;
    api.locate('Ulm').subscribe((x) => (p = x));
    http.expectOne(() => true).flush(nothing);
    expect(p).toEqual({ status: 'not_found' });
  });
});
