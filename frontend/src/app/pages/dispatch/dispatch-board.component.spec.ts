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

const trip = (over: Partial<BoardTrip>): BoardTrip => ({
  id: 't1', number: null, title: 'Wien', customer: 'Muster GmbH', date_from: '2027-05-11', date_to: '2027-05-12', time: '06:30', time_to: null, times_missing: true, depot_departure_at: null, depot_return_at: null, departure_at: null, passengers: '20',
  vehicle_type_label: 'Reisebus', status: 'entwurf', status_label: 'Zu disponieren', locked: false, vehicle_id: null, vehicle: null, driver_id: null, driver: null,
  driver2_id: null, driver2: null, external_company: null, warnings: [], conflicts: [], ...over,
});
const board = (trips: BoardTrip[], over: Partial<Board> = {}): Board => ({
  from: '2027-05-10', to: '2027-05-23', trips, absences: [], earlier: { count: 0, date: null }, later: { count: 0, date: null },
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
    expect(Array.from(select.querySelectorAll('optgroup')).map((g) => g.label)).toEqual(['Frei', 'Belegt oder abwesend']);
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

  it('verlangt nach dem Ausgeben eine Begründung', async () => {
    start(board([trip({ status: 'ausgegeben', number: 'FA-1', vehicle_id: 'v1', vehicle: 'B-01', driver_id: 'd1', driver: 'Bauer, Stefan' })]));
    drag('dragstart', row(0).querySelector('.board-bar')!);
    drag('drop', row(1));
    await settle();
    http.expectNone((r) => r.method === 'PUT');
    const modal = document.querySelector('app-reason-modal')!;
    const reason = modal.querySelector('input')!;
    reason.value = 'Bus defekt';
    reason.dispatchEvent(new Event('input'));
    modal.querySelector<HTMLButtonElement>('button[type=submit]')!.click();
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.body.reason).toBe('Bus defekt');
    expect(put.request.body.vehicle_id).toBe('v2');
    put.flush({});
    await new Promise((r) => setTimeout(r, 500));
    answerBoard(board([]));
    http.match(() => true);
  });

  it('fragt bei einer Fahrt ohne Datum zuerst nach dem Datum und springt dann dorthin', async () => {
    start(board([trip({ date_from: null, date_to: null, time: null })]));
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
    expect(el.querySelector('.board-panel')!.textContent).toContain('mit Datum und Uhrzeit');
    type('#board_from_time', '08:00');
    type('#board_to_time', '10:30');   // nur die Uhrzeit: Das Datum folgt der Abfahrt
    el.querySelector<HTMLButtonElement>('.board-panel .btn-primary')!.click();
    const put = http.expectOne((r) => r.method === 'PUT');
    expect(put.request.body.depot_departure_at).toBe(new Date('2027-06-09T08:00').toISOString());
    expect(put.request.body.depot_return_at).toBe(new Date('2027-06-09T10:30').toISOString());
    expect('driver_id' in put.request.body).toBeFalse();
    put.flush({});
    const load = http.expectOne((r) => r.url.endsWith('/board'));
    expect(load.request.params.get('from')).toBe('2027-06-07');
    load.flush(board([trip({ date_from: '2027-06-09', date_to: '2027-06-09' })], { from: '2027-06-07', to: '2027-06-20' }));
    fixture.detectChanges();
    answerAvailability();
    expect(el.querySelector('#board_vehicle')).toBeTruthy();
  });

  it('zeigt der Buchhaltung nur die Busse, ohne Ziehen und Ändern', async () => {
    start(board([trip({ vehicle_id: 'v1', vehicle: 'B-01' })], { drivers: null }), 'buchhaltung');
    expect(el.textContent).not.toContain('Bauer');
    expect(el.querySelector('[draggable="true"]')).toBeNull();
    el.querySelector<HTMLElement>('.board-bar')!.click();
    await settle();
    expect(el.querySelector('.board-panel select')).toBeNull();
    expect(el.querySelector('.board-panel')!.textContent).toContain('B-01');
  });
});
