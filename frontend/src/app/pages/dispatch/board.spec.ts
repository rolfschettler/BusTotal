import { Board, BoardTrip } from '../../core/trip-order.service';
import { EXTERNAL_ROW, addDays, barState, boardDays, boardRows, clashRows, daySpan, dropChange, hasAnyClash, hasClash, missingText, mondayOf, openTrips, periodText, rowConflicts, undatedTrips } from './board';

const trip = (over: Partial<BoardTrip> = {}): BoardTrip => ({
  id: 't', number: null, title: 'Wien', customer: null, date_from: '2027-05-10', date_to: '2027-05-10', time: null, time_to: null, times_missing: true, depot_departure_at: null, depot_return_at: null, departure_at: null, passengers: null,
  vehicle_type_label: null, status: 'entwurf', status_label: '', locked: false, vehicle_id: null, vehicle: null, driver_id: null, driver: null,
  driver2_id: null, driver2: null, external_company: null, warnings: [], conflicts: [], ...over,
});
const res = (id: string) => ({ id, name: id, detail: '', archived: false });
const board = (over: Partial<Board> = {}): Board => ({
  from: '2027-05-10', to: '2027-05-23', vehicles: [res('v1'), res('v2')], drivers: [res('d1'), res('d2')], absences: [], trips: [], earlier: { count: 0, date: null }, later: { count: 0, date: null }, ...over,
});

describe('Plantafel', () => {
  it('beginnt am Montag und verliert bei der Zeitumstellung keinen Tag', () => {
    expect(mondayOf('2027-05-10')).toBe('2027-05-10');
    expect(mondayOf('2027-05-16')).toBe('2027-05-10');
    expect(addDays('2027-03-27', 2)).toBe('2027-03-29');
    const days = boardDays('2027-03-22');
    expect(days.length).toBe(14);
    expect(days.filter((d) => d.weekend).map((d) => d.day)).toEqual(['2027-03-27', '2027-03-28', '2027-04-03', '2027-04-04']);
  });

  it('schneidet Balken am Rand ab und stellt Überschneidungen untereinander', () => {
    const rows = boardRows(board({ trips: [
      trip({ id: 'a', vehicle_id: 'v1', date_from: '2027-05-07', date_to: '2027-05-11' }),
      trip({ id: 'b', vehicle_id: 'v1', date_from: '2027-05-11', date_to: '2027-05-12' }),
      trip({ id: 'c', vehicle_id: 'v1', date_from: '2027-05-12', date_to: '2027-05-30' }),
    ] }), 'vehicles');
    expect(rows[0].bars.map((b) => [b.key, b.start, b.span, b.lane, b.before, b.after])).toEqual([
      ['a', 0, 2, 0, true, false], ['b', 1, 2, 1, false, false], ['c', 2, 12, 0, false, true],
    ]);
    expect(rows[0].lanes).toBe(2);
    expect(rows[1].lanes).toBe(1);
  });

  it('kennt die sichtbaren Tage einer Fahrt', () => {
    expect(daySpan(board(), '2027-05-12', '2027-05-13')).toEqual({ start: 2, span: 2, before: false, after: false });
    expect(daySpan(board(), '2027-05-22', '2027-05-25')).toEqual({ start: 12, span: 2, before: false, after: true });
    expect(daySpan(board(), '2027-05-24', '2027-05-25')).toBeNull();
    expect(daySpan(board(), '2027-05-08', '2027-05-09')).toBeNull();
  });

  it('ordnet Fahrten eines Tages nach der Abfahrt', () => {
    const rows = boardRows(board({ trips: [trip({ id: 'spät', vehicle_id: 'v1', time: '14:00' }), trip({ id: 'früh', vehicle_id: 'v1', time: '06:00' })] }), 'vehicles');
    expect(rows[0].bars.map((b) => b.key)).toEqual(['früh', 'spät']);
  });

  it('zeigt Fahrer 2, Abwesenheiten und Fremdunternehmer', () => {
    const b = board({
      absences: [{ driver_id: 'd2', label: 'Urlaub', start_date: '2027-05-01', end_date: '2027-05-12' }],
      trips: [trip({ driver_id: 'd1', driver2_id: 'd2' }), trip({ id: 'x', external_company: 'Huber', status: 'disponiert' })],
    });
    const drivers = boardRows(b, 'drivers');
    expect(drivers[0].bars.length).toBe(1);
    expect(drivers[1].bars.map((x) => x.absence?.label ?? x.key)).toEqual(['Urlaub', 't']);
    expect(drivers[2].id).toBe(EXTERNAL_ROW);
    expect(boardRows(b, 'vehicles').at(-1)?.bars[0].key).toBe('x');
  });

  it('listet, was noch einzuteilen ist, ohne Datum getrennt', () => {
    const b = board({ trips: [
      trip({ id: 'ohne', date_from: null, date_to: null }), trip({ id: 'zwei', date_from: '2027-05-12' }), trip({ id: 'eins', vehicle_id: 'v1' }),
      trip({ id: 'fertig', status: 'disponiert' }), trip({ id: 'entzogen', status: 'ausgegeben', driver_id: 'd1', date_from: '2027-05-13' }),
      trip({ id: 'unterwegs', status: 'ausgegeben', vehicle_id: 'v1', driver_id: 'd1' }), trip({ id: 'fremd', status: 'ausgegeben', external_company: 'Huber' }),
    ] });
    expect(openTrips(b).map((t) => t.id)).toEqual(['eins', 'zwei', 'entzogen']);
    expect(barState(trip({ status: 'ausgegeben', driver_id: 'd1' })).label).toBe('Bus fehlt');
    expect(undatedTrips(b).map((t) => t.id)).toEqual(['ohne']);
    expect(undatedTrips(board({ trips: [trip({ status: 'disponiert', date_from: null })] })).map(missingText)).toEqual(['Datum fehlt']);
    expect(missingText(trip())).toBe('Bus und Fahrer fehlen');
    expect(missingText(trip({ vehicle_id: 'v1' }))).toBe('Fahrer fehlt');
    expect(missingText(trip({ driver_id: 'd1' }))).toBe('Bus fehlt');
    expect(barState(trip({ status: 'disponiert' })).label).toBe('Eingeteilt');
  });

  it('ändert beim Ablegen nur, was gemeint ist', () => {
    const t = trip({ vehicle_id: 'v1', driver_id: 'd1', driver2_id: 'd2' });
    expect(dropChange(t, 'vehicles', 'v2', 'v1')).toEqual({ change: { vehicle_id: 'v2' } });
    expect(dropChange(t, 'vehicles', 'v1', 'v1')).toBeNull();
    expect(dropChange(t, 'drivers', 'd3', 'd1')).toEqual({ change: { driver_id: 'd3' } });
    expect(dropChange(t, 'drivers', 'd3', 'd2')).toEqual({ change: { driver2_id: 'd3' } });
    expect(dropChange(t, 'drivers', 'd2', 'd2')).toBeNull();
    expect(dropChange(t, 'drivers', 'd2', 'd1')).toEqual({ error: 'Dieser Fahrer ist auf der Fahrt schon eingeteilt.' });
    expect(dropChange(t, 'drivers', 'd1', null)).toBeNull();
    expect(dropChange(trip(), 'drivers', 'd1', null)).toEqual({ change: { driver_id: 'd1' } });
    expect(Object.keys(dropChange(trip({ external_company: 'Huber' }), 'vehicles', 'v1', EXTERNAL_ROW)!)).toEqual(['error']);
    expect(Object.keys(dropChange(trip(), 'vehicles', EXTERNAL_ROW, null)!)).toEqual(['error']);
  });

  it('zeigt einen Konflikt nur in der Ansicht, in der er liegt', () => {
    const busy = { field: 'vehicle', state: 'busy', day: '2027-05-12' } as const;
    const tight = { field: 'vehicle', state: 'tight', day: '2027-05-10' } as const;
    const absent = { field: 'driver2', state: 'absent', day: '2027-05-12' } as const;
    const a = trip({ id: 'a', vehicle_id: 'v1', driver_id: 'd1', driver2_id: 'd2', conflicts: [tight, busy, absent] });
    const b = board({ trips: [a, trip({ id: 'b', vehicle_id: 'v1', conflicts: [busy, { ...busy, day: '2027-05-14' }] }), trip({ id: 'c', vehicle_id: 'v2', conflicts: [tight] })] });
    const texts = (view: 'vehicles' | 'drivers') => boardRows(b, view).map((r) => rowConflicts(r, view).map((c) => c.text));
    expect(texts('vehicles')).toEqual([['Überschneidung 12.05. +1'], ['Knapp 10.05.']]);
    // Fahrer 1 hat nichts falsch: Nur der Bus ist doppelt verplant und Fahrer 2 abwesend
    expect(texts('drivers')).toEqual([[], ['Abwesend 12.05.']]);
    expect([hasClash(a, 'vehicles', 'v1'), hasClash(a, 'drivers', 'd1'), hasClash(a, 'drivers', 'd2')]).toEqual([true, false, true]);
    // Das Zeichen am Balken steht in beiden Ansichten, „Knapp“ allein reicht dafür nicht
    expect(b.trips.map(hasAnyClash)).toEqual([true, true, false]);
    expect([clashRows(b, 'vehicles'), clashRows(b, 'drivers')]).toEqual([1, 1]);
  });

  it('nennt Beginn und Rückkehr mit Uhrzeit, sonst nur was bekannt ist', () => {
    expect(periodText(trip({ time: '08:00', time_to: '10:30' }))).toBe('10.05., 08:00 bis 10:30 Uhr');
    expect(periodText(trip({ time: '08:00', time_to: '18:00', date_to: '2027-05-12' }), true)).toBe('10.05.2027 08:00 bis 12.05.2027 18:00 Uhr');
    expect(periodText(trip({ time: '08:00' }))).toBe('10.05., ab 08:00 Uhr');
    expect(periodText(trip({ date_from: null }))).toBe('Noch kein Datum');
  });
});
