import { registerLocaleData } from '@angular/common';
import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import localeDe from '@angular/common/locales/de';
import { LOCALE_ID, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { Board, BoardTrip } from '../../core/trip-order.service';
import { DispatchBoardComponent } from './dispatch-board.component';

registerLocaleData(localeDe);

const labels = { start: 'Abfahrt Betriebshof', end: 'Rückkehr Betriebshof', start_place: '', end_place: '' };
const leg = (id: string, day: string | null) => ({ id, title: `Strecke ${id}`, date_from: day, date_to: day, time: null, time_to: null, labels });
const trip = (over: Partial<BoardTrip>): BoardTrip => ({
  id: 't1', number: null, title: 'Wien', customer: 'Muster GmbH', date_from: '2027-05-11', date_to: '2027-05-12', time: '06:30', time_to: null, times_missing: true, starts_at: null, ends_at: null, passengers: '20',
  vehicle_type_label: 'Reisebus', status: 'entwurf', status_label: 'Zu planen', locked: false, vehicle_id: null, vehicle: null, driver_id: null, driver: null,
  driver2_id: null, driver2: null, external_company: null, warnings: [], conflicts: [], legs: [leg('l1', '2027-05-11')], ...over,
});
const board = (trips: BoardTrip[], over: Partial<Board> = {}): Board => ({
  from: '2027-05-10', to: '2027-05-23', trips, absences: [], blocks: [], earlier: { count: 0, date: null }, later: { count: 0, date: null },
  vehicles: [{ id: 'v1', name: 'B-01', detail: '49 Plätze', archived: false }, { id: 'v2', name: 'B-02', detail: '', archived: false }],
  drivers: [{ id: 'd1', name: 'Bauer, Stefan', detail: 'D', archived: false }], ...over,
});

describe('DispatchBoardComponent', () => {
  let fixture: ComponentFixture<DispatchBoardComponent>;
  let http: HttpTestingController;
  let el: HTMLElement;

  const start = (b: Board, role = 'disponent') => {
    TestBed.configureTestingModule({
      imports: [DispatchBoardComponent],
      providers: [
        provideHttpClient(), provideHttpClientTesting(), provideRouter([]), { provide: LOCALE_ID, useValue: 'de-DE' },
        { provide: AuthService, useValue: { user: signal({ role }), isLoggedIn: () => true } },
      ],
    });
    fixture = TestBed.createComponent(DispatchBoardComponent);
    http = TestBed.inject(HttpTestingController);
    el = fixture.nativeElement;
    fixture.detectChanges();
    answerBoard(b);
  };
  const settle = async () => {
    await fixture.whenStable();
    fixture.detectChanges();
  };
  const answerBoard = (b: Board) => {
    http.expectOne((r) => r.url.endsWith('/board')).flush(b);
    fixture.detectChanges();
  };
  const answerAvailability = (vehicles = {}) => {
    http.match((r) => r.url.endsWith('/availability')).forEach((r) => r.flush({ vehicles, drivers: {} }));
    fixture.detectChanges();
  };
  const drag = (type: string, target: Element) => target.dispatchEvent(new DragEvent(type, { bubbles: true, cancelable: true, dataTransfer: new DataTransfer() }));
  const row = (n: number) => el.querySelectorAll('.board-row:not(.board-days)')[n];

  afterEach(() => http.verify());

  it('zeigt vor dem Speichern, wer belegt ist, und schickt den gesehenen Stand mit', async () => {
    start(board([trip({})]));
    el.querySelector<HTMLElement>('.board-open')!.click();
    await settle();
    answerAvailability({ v1: { state: 'busy', text: 'Salzburg am 12.05.2027' } });

    const select = el.querySelector<HTMLSelectElement>('#board_vehicle')!;
    expect(Array.from(select.querySelectorAll('optgroup')).map((g) => g.label)).toEqual(['Frei', 'Belegt, abwesend oder gesperrt']);
    select.value = 'v1';
    select.dispatchEvent(new Event('change'));
    fixture.detectChanges();
    expect(el.textContent).toContain('Schon eingesetzt: Salzburg am 12.05.2027');

    el.querySelector<HTMLButtonElement>('.board-panel .btn-primary')!.click();
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.body).toEqual({ vehicle_id: 'v1', driver_id: null, driver2_id: null, base: { vehicle_id: null, external_company: null, driver_id: null, driver2_id: null } });
    put.flush({});
    answerBoard(board([trip({ vehicle_id: 'v1', vehicle: 'B-01', warnings: ['Doppelt'] })]));
    answerAvailability();
    expect(select.value).toBe('v1');
    expect(el.querySelector('.board-panel')!.textContent).toContain('Fahrer fehlt noch');
    expect(row(0).querySelector('.board-bar')).toBeTruthy();
    expect(el.querySelector('.board-panel .btn-primary')).toBeNull();
  });

  it('teilt durch Ziehen auf eine Zeile ein und zeigt dabei die Belegung', async () => {
    start(board([trip({})]));
    drag('dragstart', el.querySelector('.board-open')!);
    answerAvailability({ v2: { state: 'busy', text: 'Rom' } });
    expect(row(0).textContent).toContain('frei');
    expect(row(1).textContent).toContain('belegt');
    // Die Maus steht über dem letzten Tag, die Vorschau trotzdem am 11. und 12. Mai
    const cells = row(1).querySelectorAll('.board-cell');
    drag('dragover', cells[cells.length - 1]);
    fixture.detectChanges();
    expect(row(1).classList).toContain('drop-over');
    expect(row(1).querySelector<HTMLElement>('.board-preview')!.style.gridColumn).toBe('3 / span 2');
    expect(row(0).querySelector('.board-preview')).toBeNull();
    expect(el.querySelectorAll('.board-day.drag-day').length).toBe(2);
    drag('drop', cells[cells.length - 1]);
    await settle();
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.body.vehicle_id).toBe('v2');
    expect('driver_id' in put.request.body).toBeFalse();
    expect('date_from' in put.request.body).toBeFalse();
    fixture.detectChanges();
    expect(el.querySelector('.board-preview, .drag-day')).toBeNull();
    put.flush({});
    answerBoard(board([trip({ vehicle_id: 'v2', vehicle: 'B-02' })]));
    answerAvailability();
  });

  it('Bus bleibt am Ziel: Ziehen ändert alle Fahrten ohne Rückfrage', async () => {
    const stay = { count: 3, issued: [] };
    start(board([trip({ stay })]));
    drag('dragstart', el.querySelector('.board-open')!);
    answerAvailability();
    drag('drop', row(1));
    await settle();
    answerAvailability();
    expect(el.textContent).toContain('Bus und Fahrer gelten für alle 3 Fahrten.');
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.body.vehicle_id).toBe('v2');
    put.flush({});
    answerBoard(board([trip({ stay, vehicle_id: 'v2', vehicle: 'B-02' })]));
    answerAvailability();
    expect(el.textContent).toContain('Bus und Fahrer gelten jetzt für alle 3 Fahrten.');
  });

  it('teilt über „Fahrer 2“ oben einen zweiten Fahrer aus der Liste links ein', async () => {
    const b = board([trip({ vehicle_id: 'v1', vehicle: 'B-01', driver_id: 'd1', driver: 'Bauer, Stefan', status: 'disponiert' })]);
    b.drivers!.push({ id: 'd2', name: 'Huber, Josef', detail: 'D', archived: false });
    start(b);
    expect(el.querySelector('.board-open')).toBeNull();
    Array.from(el.querySelectorAll<HTMLButtonElement>('.list-head button')).find((x) => x.textContent!.trim() === 'Fahrer 2')!.click();
    fixture.detectChanges();
    const item = el.querySelector('.board-open')!;
    expect(item.textContent).toContain('Fahrer 1: Bauer, Stefan');
    drag('dragstart', item);
    answerAvailability();
    expect(row(0).textContent).toContain('ist Fahrer 1');
    expect(row(1).textContent).toContain('frei');
    drag('drop', row(1));
    await settle();
    const { base, ...change } = http.expectOne((r) => r.method === 'PUT').request.body;
    expect(change).toEqual({ driver2_id: 'd2' });
    expect(base.driver_id).toBe('d1');
    http.match(() => true);
  });

  it('führt mit „+ Fahrer 2“ am Balken direkt in das Feld', async () => {
    start(board([trip({ vehicle_id: 'v1', vehicle: 'B-01', driver_id: 'd1', driver: 'Bauer, Stefan', status: 'disponiert' })]));
    document.body.appendChild(el);
    const note = el.querySelector('.list-note')!;
    expect(note.textContent).toContain('auf einen Bus');
    expect(note.classList).not.toContain('invisible');
    row(0).querySelector<HTMLElement>('.board-add')!.click();
    await settle();
    answerAvailability();
    expect(document.activeElement?.id).toBe('board_driver2');
    expect(note.classList).toContain('invisible');
  });

  it('lädt den neuen Stand, wenn jemand anders schneller war', async () => {
    start(board([trip({})]));
    drag('dragstart', el.querySelector('.board-open')!);
    drag('drop', row(1));
    await settle();
    http.expectOne((r) => r.method === 'PUT').flush({ message: 'Jemand anders war schneller.', errors: { conflict: ['Jemand anders war schneller.'] } }, { status: 422, statusText: 'x' });
    answerBoard(board([trip({ vehicle_id: 'v1', vehicle: 'B-01' })]));
    answerAvailability();
    expect(el.querySelector('.board-panel .alert-danger')!.textContent).toContain('schneller');
    expect(el.querySelector<HTMLSelectElement>('#board_vehicle')!.value).toBe('v1');
  });

  it('weist nach dem Ausgeben auf den Fahrer hin und speichert dann', async () => {
    start(board([trip({ status: 'ausgegeben', number: 'FA-1', vehicle_id: 'v1', vehicle: 'B-01', driver_id: 'd1', driver: 'Bauer, Stefan' })]));
    drag('dragstart', row(0).querySelector('.board-bar')!);
    drag('drop', row(1));
    await settle();
    http.expectNone((r) => r.method === 'PUT');
    const modal = document.querySelector('app-confirm-modal')!;
    expect(modal.querySelector('input')).toBeNull();
    modal.querySelector<HTMLButtonElement>('.btn-primary')!.click();
    await new Promise((r) => setTimeout(r, 500));
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.body.vehicle_id).toBe('v2');
    put.flush({});
    await new Promise((r) => setTimeout(r, 500));
    answerBoard(board([]));
    http.match(() => true);
  });

  it('fragt bei einer Fahrt ohne Datum zuerst nach dem Datum und springt dann dorthin', async () => {
    start(board([trip({ date_from: null, date_to: null, time: null, legs: [leg('l1', null)] })]));
    const item = el.querySelector<HTMLElement>('.board-open')!;
    expect(item.textContent).toContain('Datum fehlt');
    expect(item.getAttribute('draggable')).toBeNull();
    item.click();
    await settle();
    expect(el.querySelector('#board_vehicle')).toBeNull();
    const type = (id: string, value: string) => {
      const field = el.querySelector<HTMLInputElement>(id)!;
      field.value = value;
      field.dispatchEvent(new Event('input'));
      fixture.detectChanges();
    };
    type('#board_from_date', '2027-06-09');
    el.querySelector<HTMLButtonElement>('.board-panel .btn-primary')!.click();
    fixture.detectChanges();
    expect(el.querySelector('.board-panel')!.textContent).toContain('Bitte Datum und Uhrzeit angeben.');
    // Nur was fehlt, ist rot: Das Datum der Abfahrt steht schon da
    expect(Array.from(el.querySelectorAll('.board-panel .is-invalid'), (f) => f.id)).toEqual(['board_from_time', 'board_to_date', 'board_to_time']);
    type('#board_from_time', '08:00');
    type('#board_to_time', '10:30');   // nur die Uhrzeit: Das Datum folgt der Abfahrt
    el.querySelector<HTMLButtonElement>('.board-panel .btn-primary')!.click();
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.body.legs).toEqual([{ id: 'l1', starts_at: new Date('2027-06-09T08:00').toISOString(), ends_at: new Date('2027-06-09T10:30').toISOString() }]);
    expect('driver_id' in put.request.body).toBeFalse();
    put.flush({});
    const load = http.expectOne((r) => r.url.endsWith('/board'));
    expect(load.request.params.get('from')).toBe('2027-06-01');
    load.flush(board([trip({ date_from: '2027-06-09', date_to: '2027-06-09' })], { from: '2027-06-07', to: '2027-06-20' }));
    fixture.detectChanges();
    answerAvailability();
    expect(el.querySelector('#board_vehicle')).toBeTruthy();
  });

  it('öffnet mit einem Klick den Tag mit Uhrzeiten, behält die Fahrt und teilt dort genauso ein', async () => {
    const timed = trip({ time: '06:00', time_to: '18:00', date_to: '2027-05-11', times_missing: false, vehicle_id: 'v1', vehicle: 'B-01', driver_id: 'd1', driver: 'Bauer, Stefan' });
    start(board([timed]));
    row(0).querySelector<HTMLElement>('.board-bar')!.click();
    await settle();
    answerAvailability();
    el.querySelectorAll<HTMLElement>('.board-day')[1].click();
    await settle();
    const load = http.expectOne((r) => r.url.endsWith('/board'));
    expect([load.request.params.get('from'), load.request.params.get('days')]).toEqual(['2027-05-11', '1']);
    load.flush(board([timed], { from: '2027-05-11', to: '2027-05-11' }));
    fixture.detectChanges();
    answerAvailability();
    expect(el.querySelector('.board-panel')).toBeTruthy();
    expect(el.querySelectorAll('.board-day').length).toBe(24);
    const bar = row(0).querySelector<HTMLElement>('.board-bar')!;
    expect([bar.style.marginLeft, bar.style.width]).toEqual(['25%', 'calc(50% - 2px)']);
    expect(bar.textContent).toContain('Bauer, Stefan');
    expect(el.querySelector('.board-now')).toBeNull();

    drag('dragstart', bar);
    answerAvailability();
    drag('dragover', row(1));
    fixture.detectChanges();
    expect(row(1).querySelector<HTMLElement>('.board-preview')!.style.marginLeft).toBe('25%');
    expect(el.querySelectorAll('.board-day.drag-day').length).toBe(12);
    drag('dragend', bar);
    fixture.detectChanges();

    // Weiter blättert einen Tag, „Monat“ zeigt den ganzen Kalendermonat
    const press = (text: string) => Array.from(el.querySelectorAll<HTMLButtonElement>('.list-head button')).find((b) => b.textContent!.includes(text))!.click();
    press('Weiter');
    await settle();
    const next = http.expectOne((r) => r.url.endsWith('/board'));
    expect(next.request.params.get('from')).toBe('2027-05-12');
    next.flush(board([], { from: '2027-05-12', to: '2027-05-12' }));
    press('Monat');
    await settle();
    const month = http.expectOne((r) => r.url.endsWith('/board'));
    expect([month.request.params.get('from'), month.request.params.get('days')]).toEqual(['2027-05-01', '31']);
    month.flush(board([], { from: '2027-05-01', to: '2027-05-31' }));
    fixture.detectChanges();
    expect(el.querySelectorAll('.board-day').length).toBe(31);
  });

  it('rollt waagerecht zum Tag der Fahrt, die links angeklickt wird, und die Namen bleiben stehen', async () => {
    start(board([trip({ date_from: '2027-05-28', date_to: '2027-05-28' })], { from: '2027-05-01', to: '2027-05-31' }));
    document.body.appendChild(el);
    el.style.width = '1200px';
    el.style.height = '600px';
    const main = el.querySelector<HTMLElement>('.board-main')!;
    main.scrollLeft = 0;
    expect(main.scrollWidth).toBeGreaterThan(main.clientWidth);
    el.querySelector<HTMLElement>('.board-open')!.click();
    await settle();
    answerAvailability();
    const box = (e: Element) => e.getBoundingClientRect();
    const day = box(el.querySelectorAll('.board-day')[27]);
    const name = box(row(0).querySelector('.board-name')!);
    expect(main.scrollLeft).toBeGreaterThan(0);
    expect(day.left).toBeGreaterThanOrEqual(name.right - 1);
    expect(day.right).toBeLessThanOrEqual(box(main).right + 1);
    expect(Math.abs(name.left - box(main).left)).toBeLessThan(2);
  });

  it('führt vom roten Text in der Zeile zum Tag und zur Fahrt, beim nächsten Klick zum nächsten Tag', async () => {
    const busy = (day: string) => ({ field: 'vehicle', state: 'busy', day }) as const;
    const on = (id: string, day: string) => trip({ id, title: 'Fahrt ' + id, date_from: day, date_to: day, vehicle_id: 'v1', vehicle: 'B-01', conflicts: [busy(day)] });
    const trips = [on('a', '2027-05-01'), on('b', '2027-05-28')];
    start(board(trips, { from: '2027-05-01', to: '2027-05-31' }));
    document.body.appendChild(el);
    el.style.width = '1200px';
    el.style.height = '600px';
    const main = el.querySelector<HTMLElement>('.board-main')!;
    main.scrollLeft = 900;
    const jump = async () => {
      row(0).querySelector<HTMLElement>('.board-jump')!.click();
      await settle();
      answerAvailability();
    };
    expect(row(0).querySelector('.board-jump')!.textContent).toBe('Überschneidung 01.05. +1');
    await jump();
    expect(main.scrollLeft).toBe(0);
    expect(el.querySelector('.board-panel')!.textContent).toContain('Fahrt a');
    await jump();
    expect(main.scrollLeft).toBeGreaterThan(0);
    expect(el.querySelector('.board-panel')!.textContent).toContain('Fahrt b');
    await jump();
    expect(el.querySelector('.board-panel')!.textContent).toContain('Fahrt a');
  });

  it('führt in der Tagesansicht vom roten Text zum anderen Tag und behält die Fahrt', async () => {
    const long = trip({ date_from: '2027-05-10', date_to: '2027-05-12', vehicle_id: 'v1', vehicle: 'B-01', conflicts: [{ field: 'vehicle', state: 'busy', day: '2027-05-12' }] });
    start(board([long]));
    const answer = (day: string) => {
      const load = http.expectOne((r) => r.url.endsWith('/board'));
      expect(load.request.params.get('from')).toBe(day);
      load.flush(board([long], { from: day, to: day }));
      fixture.detectChanges();
    };
    el.querySelectorAll<HTMLElement>('.board-day')[0].click();
    await settle();
    answer('2027-05-10');
    row(0).querySelector<HTMLElement>('.board-jump')!.click();
    await settle();
    answerAvailability();
    answer('2027-05-12');
    await settle();
    http.match((r) => r.url.endsWith('/availability')).forEach((r) => r.flush({ vehicles: {}, drivers: {} }));
    expect(el.querySelector('.board-panel')).toBeTruthy();
  });

  it('zeigt eine Reise mit mehreren Strecken als einen Eintrag und teilt sie einmal ein', async () => {
    start(board([trip({ id: 'a', title: 'Klassenfahrt', date_to: '2027-05-14', legs: [leg('Hin', '2027-05-11'), leg('Rück', '2027-05-14')] })]));
    expect(el.querySelectorAll('.board-open').length).toBe(1);
    expect(el.querySelector('.board-open')!.textContent).toContain('Reise mit 2 Strecken');
    el.querySelector<HTMLElement>('.board-open')!.click();
    await settle();
    answerAvailability();
    const panel = el.querySelector('.board-panel')!;
    expect(panel.textContent).toContain('gelten für alle 2 Strecken');
    expect(panel.textContent).toContain('Strecke Rück');
  });

  it('schickt eine Reise ohne Tage zum Fahrtauftrag, weil jede Strecke eigene Zeiten hat', async () => {
    start(board([trip({ date_from: null, date_to: null, time: null, legs: [leg('Hin', null), leg('Rück', null)] })]));
    el.querySelector<HTMLElement>('.board-open')!.click();
    await settle();
    expect(el.querySelector('.board-panel form')).toBeNull();
    expect(el.querySelector('.board-panel a')!.textContent).toContain('Fahrtauftrag öffnen');
  });

  it('zeigt am heutigen Tag die aktuelle Uhrzeit', async () => {
    start(board([]));
    const p = (n: number) => String(n).padStart(2, '0');
    const now = new Date();
    const day = `${now.getFullYear()}-${p(now.getMonth() + 1)}-${p(now.getDate())}`;
    fixture.componentInstance.showMode('day');
    await settle();
    answerBoard(board([], { from: day, to: day }));
    expect(el.querySelectorAll('.board-now').length).toBe(2);
  });

  it('zeigt der Buchhaltung nur die Busse, ohne Ziehen und Ändern', async () => {
    start(board([trip({ vehicle_id: 'v1', vehicle: 'B-01' })], { drivers: null }), 'buchhaltung');
    expect(el.textContent).not.toContain('Bauer');
    expect(el.querySelector('[draggable="true"], .board-add, .list-note')).toBeNull();
    el.querySelector<HTMLElement>('.board-bar')!.click();
    await settle();
    expect(el.querySelector('.board-panel select')).toBeNull();
    expect(el.querySelector('.board-panel')!.textContent).toContain('B-01');
  });

  it('rückerfasste Fahrt in einer Sperre ist rot, die Taste führt zur Sperre', async () => {
    start(board([trip({ status: 'erledigt', status_label: 'Rückerfasst', locked: true, vehicle_id: 'v1', vehicle: 'B-01', warnings: ['Der Bus war gesperrt'], conflicts: [{ field: 'vehicle', state: 'blocked', day: '2027-05-11' }] })],
      { blocks: [{ vehicle_id: 'v1', label: 'Werkstatt', start_date: '2027-05-10', end_date: '2027-05-13' }] }));
    const bar = el.querySelector<HTMLElement>('.board-bar.is-clash')!;
    expect(row(0).textContent).toContain('Gesperrt 11.05.');
    bar.click();
    await settle();
    answerAvailability();
    const link = Array.from(el.querySelectorAll('a')).find((a) => a.textContent!.includes('Sperre öffnen'))!;
    expect(link.getAttribute('href')).toBe('/fahrzeuge/v1#sperren');
  });
});
