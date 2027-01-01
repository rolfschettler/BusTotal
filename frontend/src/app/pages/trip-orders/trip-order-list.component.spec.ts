import { registerLocaleData } from '@angular/common';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import localeDe from '@angular/common/locales/de';
import { LOCALE_ID, Type, signal } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { WorkListTileComponent } from '../dashboard/tiles/work-list.tile';
import { TripOrderListComponent } from './trip-order-list.component';

registerLocaleData(localeDe);

const row = (id: string, status: string, next_step: unknown) => ({ id, title: 'Fahrt ' + id, number: null, status, status_label: status, bus_no: 1, legs: [], date_from: '2027-05-10', date_to: '2027-05-10', next_step });
const page = (data: unknown[]) => ({ data, current_page: 1, last_page: 1, total: data.length });

describe('Fahrtaufträge: was ist zu tun', () => {
  let http: HttpTestingController;
  const create = <T>(type: Type<T>, params = {}, role = 'disponent') => {
    TestBed.configureTestingModule({
      imports: [type],
      providers: [
        provideHttpClient(), provideHttpClientTesting(), provideRouter([]), { provide: LOCALE_ID, useValue: 'de-DE' },
        { provide: AuthService, useValue: { user: signal({ role }), isLoggedIn: () => true } },
        { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(params) } } },
      ],
    });
    const fixture = TestBed.createComponent(type);
    http = TestBed.inject(HttpTestingController);
    fixture.detectChanges();
    return fixture;
  };
  const list = () => http.expectOne((r) => r.url === '/api/trip-orders');
  afterEach(() => http.verify());

  it('beginnt mit „Laufende“ und nennt je Fahrt Grund, Taste und Ziel', () => {
    const f = create(TripOrderListComponent);
    const req = list();
    expect(req.request.params.get('step')).toBe('laufend');
    req.flush(page([
      row('a', 'entwurf', { step: 'einteilen', label: 'Disponieren', text: 'Bus und Fahrer fehlen', soon: true }),
      row('b', 'ausgegeben', { step: 'erfassen', label: 'Rückerfassen', text: 'Die Fahrt ist vorbei', soon: true }),
      { ...row('c', 'disponiert', { step: 'abrechnen', label: 'Abrechnen', text: 'Die Fahrt ist vorbei', soon: true }), customer: { id: 'k7', customer_number: 'K', display_name: 'Werk' } },
      row('d', 'ausgegeben', { step: 'abwarten', label: null, text: 'Beim Fahrer, nach der Fahrt rückerfassen', soon: false }),
      row('e', 'erledigt', { step: 'zahlung', label: 'Zahlung erfassen', text: 'RE-1 überfällig seit 01.05.2027', soon: true, document_id: 'r1' }),
    ]));
    f.detectChanges();
    const el: HTMLElement = f.nativeElement;
    expect(el.textContent).toContain('Bus und Fahrer fehlen');
    expect(Array.from(el.querySelectorAll('tbody a.btn')).map((a) => [a.textContent, a.getAttribute('href')])).toEqual([
      ['Disponieren', '/fahrtauftraege/a'], ['Rückerfassen', '/fahrtauftraege/b/rueckerfassung'], ['Abrechnen', '/fahrtauftraege/monatsrechnung?kunde=k7&monat=2027-05'], ['Zahlung erfassen', '/belege/r1#zahlungen'],
    ]);

    // Ausgegeben, aber noch nicht gefahren: bleibt sichtbar, nur ohne Taste
    expect(el.textContent).toContain('Beim Fahrer, nach der Fahrt rückerfassen');

    const press = (t: string) => Array.from(el.querySelectorAll('button')).find((b) => b.textContent!.trim() === t)!.click();
    press('Zu tun');
    const todo = list();
    expect(todo.request.params.get('step')).toBe('zu_tun');
    todo.flush({ ...page([{ ...row('g', 'disponiert', { step: 'berechnen', label: 'Rechnung öffnen', text: 'Rechnung ist noch Entwurf', soon: true, document_id: 'r2' }), group: { count: 25, to: '2027-05-31' } }]), trips: 25, waiting: 1 });
    f.detectChanges();
    // Regelmäßige Fahrten derselben Rechnung sind eine Zeile, und „Zu tun“ nennt, was es weglässt
    expect(el.querySelector('tbody')!.textContent).toMatch(/Fahrt g[\s\S]*25 regelmäßige Fahrten[\s\S]*10\.05\.2027\s+– 31\.05\.2027/);
    expect(el.querySelector('tbody a')!.getAttribute('href')).toBe('/belege/r2');
    expect(el.querySelector('.list-note')!.textContent).toContain('Eine weitere Fahrt läuft');
    press('Alle');
    const all = list();
    expect(all.request.params.has('step')).toBeFalse();
    all.flush(page([]));
  });

  it('trennt kommende von vergangenen Fahrten und nennt die Seite der vergangenen', () => {
    const f = create(TripOrderListComponent);
    list().flush({ ...page([{ ...row('a', 'ausgegeben', null), period: 'upcoming' }, { ...row('b', 'ausgegeben', null), period: 'upcoming' }, { ...row('c', 'ausgegeben', null), period: 'past' }]), last_page: 3, past_page: 2 });
    f.detectChanges();
    const el: HTMLElement = f.nativeElement;
    expect(Array.from(el.querySelectorAll('tbody th')).map((t) => t.textContent)).toEqual(['Kommende Fahrten', 'Vergangene Fahrten, noch offen']);
    Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Dorthin')!.click();
    expect(list().request.params.get('page')).toBe('2');
  });

  it('meldet nach „Regelmäßige Fahrten anlegen“, was entstanden ist', () => {
    history.replaceState({ seriesMessage: '20 Fahrten angelegt. Ein Termin gab es schon.' }, '');
    const f = create(TripOrderListComponent);
    history.replaceState(null, '');
    list().flush(page([]));
    f.detectChanges();
    expect(f.nativeElement.querySelector('.alert-success').textContent).toBe('20 Fahrten angelegt. Ein Termin gab es schon.');
  });

  it('öffnet von der Startseite aus gleich die Fahrten zum Umplanen', () => {
    create(TripOrderListComponent, { step: 'umplanen' });
    expect(list().request.params.get('step')).toBe('umplanen');
  });

  it('nach dem neuen Ausdruck verschwindet „Fahrer informieren“ von selbst', () => {
    const f = create(TripOrderListComponent);
    const changed = row('a', 'ausgegeben', { step: 'informieren', label: 'Fahrtauftrag öffnen', text: 'Nach dem Ausgeben geändert', soon: true });
    list().flush(page([changed]));
    f.componentInstance.openPdf(f.componentInstance.rows()[0]);
    http.expectOne('/api/trip-orders/a/pdf').flush(new Blob());
    list().flush(page([]));
  });

  it('zeigt von einer Reise aus alle ihre Fahrten', () => {
    create(TripOrderListComponent, { journey_id: 'j1' });
    const req = list();
    expect([req.request.params.get('journey_id'), req.request.params.get('step')]).toEqual(['j1', null]);
  });


  it('zeigt auf der Startseite eine einzige Liste mit Grund und Taste je Zeile', () => {
    const f = create(WorkListTileComponent);
    const item = (over: object) => ({ kind: 'trip', id: 't', title: 'T', number: null, customer: 'Schule', date_from: '2027-01-06', date_to: '2027-01-06', count: 1, step: 'einteilen', text: 'x', action: 'Disponieren', tone: null, ...over });
    http.expectOne((r) => r.url === '/api/worklist').flush({ current_page: 1, last_page: 2, total: 18, later: 3, later_replan: 2, later_processes: 2, until: '2027-01-26', data: [
      item({ id: 't1', title: 'Ausflug 10 Klasse', number: 'FA-6', step: 'abwarten', text: 'Beim Fahrer', action: null }),
      item({ id: 't2', bus: 'Bus 2', step: 'erfassen', action: 'Rückerfassen' }),
      item({ id: 't3', step: 'abrechnen', action: 'Abrechnen', count: 2, customer_id: 'k7' }),
      item({ kind: 'document', id: 'd1', step: 'zahlung', action: 'Zahlung erfassen', tone: 'danger' }),
      item({ kind: 'journey', id: 'j1', step: 'beleg', text: 'Reise geplant, noch kein Angebot', action: 'Angebot erstellen' }),
    ] });
    f.detectChanges();
    const el: HTMLElement = f.nativeElement;
    expect(el.querySelector('tbody tr')!.textContent).toMatch(/06\.01\.2027\s*Ausflug 10 Klasse\s*FA-6\s*Schule\s*Beim Fahrer/);
    expect(Array.from(el.querySelectorAll('a.btn')).map((a) => a.getAttribute('href'))).toEqual(['/fahrtauftraege/t2/rueckerfassung', '/fahrtauftraege/monatsrechnung?kunde=k7&monat=2027-01', '/belege/d1#zahlungen', '/reisen/j1']);
    expect(el.textContent).toContain('2 spätere Reisen warten');
    expect(el.textContent).toContain('3 weitere Fahrten finden erst nach dem 26.01.2027 statt');
    expect(Array.from(el.querySelectorAll('a')).find((a) => a.textContent === 'Fahrten zum Umplanen')!.getAttribute('href')).toBe('/fahrtauftraege?step=umplanen');
    expect(el.textContent).toContain('2 davon sind umzuplanen');
    expect(el.textContent).toContain('Bus 2');
    Array.from(el.querySelectorAll('button')).find((b) => b.textContent === 'Weiter')!.click();
    http.expectOne((r) => r.url === '/api/worklist' && r.params.get('page') === '2' && r.params.get('range') === 'woche');

    // Anderer Zeitraum: von vorn
    const select = el.querySelector('select')!;
    expect(Array.from(select.options).map((o) => o.text)).toEqual(['1 Woche', '1 Monat', '3 Monate']);
    select.value = 'quartal';
    select.dispatchEvent(new Event('change'));
    http.expectOne((r) => r.url === '/api/worklist' && r.params.get('page') === '1' && r.params.get('range') === 'quartal');
  });
});
