import { Board, BoardTrip } from '../../core/trip-order.service';
import { EXTERNAL_ROW, addDays, barPartners, barState, boardDays, boardRows, canAddDriver2, clashRows, daySpan, dropChange, hasAnyClash, hasClash, legsOfDay, missingText, monthEnd, monthStart, openTrips, periodText, rowConflicts, standingParts, touchesHour, tripHours, undatedTrips, withoutDriver2 } from './board';

const trip = (over: Partial<BoardTrip> = {}): BoardTrip => ({
  id: 't', number: null, title: 'Wien', customer: null, date_from: '2027-05-10', date_to: '2027-05-10', time: null, time_to: null, times_missing: false, starts_at: null, ends_at: null, passengers: null,
  vehicle_type_label: null, status: 'entwurf', status_label: '', locked: false, vehicle_id: null, vehicle: null, driver_id: null, driver: null,
  driver2_id: null, driver2: null, external_company: null, warnings: [], conflicts: [], legs: [], ...over,
});
const res = (id: string) => ({ id, name: id, detail: '', archived: false });
const board = (over: Partial<Board> = {}): Board => ({
  from: '2027-05-10', to: '2027-05-23', vehicles: [res('v1'), res('v2')], drivers: [res('d1'), res('d2')], absences: [], blocks: [], trips: [], earlier: { count: 0, date: null }, later: { count: 0, date: null }, ...over,
});

describe('Plantafel', () => {
  it('zeigt den Kalendermonat und verliert bei der Zeitumstellung keinen Tag', () => {
    expect(monthStart('2027-05-16')).toBe('2027-05-01');
    expect([monthStart('2026-12-31', 1), monthStart('2027-01-31', -1), monthStart('2027-01-31', 1)]).toEqual(['2027-01-01', '2026-12-01', '2027-02-01']);
    expect([monthEnd('2028-02-10'), monthEnd('2026-12-01')]).toEqual(['2028-02-29', '2026-12-31']);
    expect(boardDays('2027-03-01', '2027-03-31').length).toBe(31);
    expect(addDays('2027-03-27', 2)).toBe('2027-03-29');
    const days = boardDays('2027-03-22', '2027-04-04');
    expect(days.length).toBe(14);
    expect(days.filter((d) => d.weekend).map((d) => d.day)).toEqual(['2027-03-27', '2027-03-28', '2027-04-03', '2027-04-04']);
  });

  it('zeigt Standtage einer Reise im Balken und am Tag, was gefahren wird', () => {
    const leg = (id: string, day: string, over = {}) => ({ id, title: id, date_from: day, date_to: day, time: null, time_to: null, labels: { start: '', end: '', start_place: '', end_place: '' }, ...over });
    const t = trip({ vehicle_id: 'v1', date_from: '2027-05-10', date_to: '2027-05-14', legs: [leg('Hin', '2027-05-10', { time: '06:00' }), leg('Ausflug', '2027-05-13', { time: '09:00', time_to: '17:00' }), leg('Rück', '2027-05-14')] });
    const month = board({ trips: [t] });
    expect(standingParts(month, boardRows(month, 'vehicles')[0].bars[0])).toEqual([{ left: 20, width: 40 }]);
    // Der Standtag am Rand der Tafel, und einfache Fahrten haben keinen
    const late = board({ from: '2027-05-12', trips: [t] });
    expect(standingParts(late, boardRows(late, 'vehicles')[0].bars[0])[0].left).toBe(0);
    expect(standingParts(month, { trip: trip(), start: 0, span: 1 })).toEqual([]);
    expect([legsOfDay(t, '2027-05-10'), legsOfDay(t, '2027-05-11'), legsOfDay(t, '2027-05-13'), legsOfDay(trip(), '2027-05-10')])
      .toEqual([['ab 06:00 Hin'], ['Bus steht am Ziel'], ['09:00 – 17:00 Ausflug'], []]);
  });

  it('zeigt zwischen zwei Fahrten, dass der Bus am Ziel wartet', () => {
    const hin = trip({ id: 'hin', vehicle_id: 'v1', time: '08:00', time_to: '12:00', waits: { date: '2027-05-13', time: '06:00' } });
    const back = trip({ id: 'back', vehicle_id: 'v1', date_from: '2027-05-13', date_to: '2027-05-13', time: '06:00', time_to: '10:00' });
    const bars = (over: Partial<Board>) => boardRows(board({ trips: [hin, back], ...over }), 'vehicles')[0].bars;
    expect(bars({}).map((b) => [b.key, b.start, b.span, b.lane])).toEqual([['hin', 0, 1, 0], ['whin', 1, 2, 0], ['back', 3, 1, 0]]);
    // Die Hinfahrt liegt vor dem ersten Tag der Tafel: Gewartet wird trotzdem sichtbar
    expect(bars({ from: '2027-05-12' }).map((b) => [b.key, b.start, b.before])).toEqual([['whin', 0, true], ['back', 1, false]]);
    const day = (d: string) => bars({ from: d, to: d }).map((b) => [b.key, b.hours!.left, b.hours!.width, b.lane]);
    expect(day('2027-05-10')).toEqual([['hin', (8 / 24) * 100, (4 / 24) * 100, 0], ['whin', 50, 50, 0]]);
    expect(day('2027-05-11')).toEqual([['whin', 0, 100, 0]]);
    expect(day('2027-05-13').map((b) => b[0])).toEqual(['whin', 'back']);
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

  it('zeichnet den Tag in echter Länge und stellt nur Überschneidungen untereinander', () => {
    const at = (id: string, time: string, time_to: string, over: Partial<BoardTrip> = {}) => trip({ id, vehicle_id: 'v1', time, time_to, times_missing: false, ...over });
    const rows = boardRows(board({ to: '2027-05-10', trips: [
      at('spät', '12:00', '18:00'), at('früh', '06:00', '12:00'), at('quer', '09:00', '15:00'),
      at('gestern', '08:00', '03:00', { date_from: '2027-05-09' }), at('morgen', '21:00', '08:00', { date_to: '2027-05-11' }),
      at('vorbei', '08:00', '09:00', { date_from: '2027-05-09', date_to: '2027-05-09' }),
    ] }), 'vehicles');
    expect(rows[0].bars.map((b) => [b.key, b.hours!.left, b.hours!.width, b.lane, b.before, b.after])).toEqual([
      ['gestern', 0, 12.5, 0, true, false], ['früh', 25, 25, 0, false, false], ['quer', 37.5, 25, 1, false, false],
      ['spät', 50, 25, 0, false, false], ['morgen', 87.5, 12.5, 0, false, true],
    ]);
    expect(rows[0].lanes).toBe(2);
  });

  it('füllt den Tag, wenn Abfahrt oder Rückkehr fehlt', () => {
    expect(tripHours('2027-05-10', trip({ time: '08:00', times_missing: true }))).toEqual({ left: 0, width: 100, untimed: true });
    // Mitten in einer mehrtägigen Fahrt ist sicher, dass der Bus unterwegs ist
    expect(tripHours('2027-05-10', trip({ date_from: '2027-05-09', date_to: '2027-05-11' }))).toEqual({ left: 0, width: 100, untimed: false });
    expect(tripHours('2027-05-10', trip({ date_from: null }))).toBeNull();
  });

  it('zeigt einen abwesenden Fahrer am ganzen Tag und Fahrten darunter', () => {
    const b = board({ to: '2027-05-10', absences: [{ driver_id: 'd1', label: 'Urlaub', start_date: '2027-05-10', end_date: '2027-05-10' }], trips: [trip({ driver_id: 'd1', time: '06:00', time_to: '07:00', times_missing: false })] });
    expect(boardRows(b, 'drivers')[0].bars.map((x) => [x.key, x.hours!.width > 99, x.lane])).toEqual([['a0', true, 0], ['t', false, 1]]);
  });

  it('zeigt einen gesperrten Bus nur bei den Bussen, Fahrten darunter', () => {
    const b = board({ blocks: [{ vehicle_id: 'v1', label: 'Werkstatt', start_date: '2027-05-01', end_date: '2027-05-12' }], trips: [trip({ vehicle_id: 'v1', driver_id: 'd1' })] });
    expect(boardRows(b, 'vehicles')[0].bars.map((x) => [x.absence?.label ?? x.key, x.start, x.span, x.lane, x.before])).toEqual([['Werkstatt', 0, 3, 0, true], ['t', 0, 1, 1, false]]);
    expect(boardRows(b, 'vehicles')[1].bars).toEqual([]);
    expect(boardRows(b, 'drivers')[0].bars.map((x) => x.key)).toEqual(['t']);
  });

  it('nennt am Balken beide Fahrer und beim Fahrer den Kollegen', () => {
    const t = trip({ status: 'disponiert', vehicle_id: 'v1', vehicle: 'B-01', driver_id: 'd1', driver: 'Bauer', driver2_id: 'd2', driver2: 'Huber' });
    expect(barPartners(t, 'vehicles', 'v1')).toEqual(['Bauer', 'Huber']);
    expect(barPartners(t, 'drivers', 'd1')).toEqual(['B-01', 'mit Huber']);
    expect(barPartners(t, 'drivers', 'd2')).toEqual(['B-01', 'mit Bauer']);
    expect(barPartners({ ...t, status: 'entwurf', driver_id: null, driver: null }, 'vehicles', 'v1')).toEqual(['Fahrer fehlt', 'Huber']);
  });

  it('kennt die Stunden, die ein Balken berührt', () => {
    const bar = tripHours('2027-05-10', trip({ time: '08:30', time_to: '10:00', times_missing: false }))!;
    expect([7, 8, 9, 10].map((h) => touchesHour(bar, h))).toEqual([false, true, true, false]);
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
    const crew = { vehicle_id: 'v1', driver_id: 'd1', times_missing: true };
    expect(missingText(trip({ ...crew, destination_missing: true }))).toBe('Ziel und Uhrzeiten fehlen');
    expect(missingText(trip({ ...crew, times_missing: false, destination_missing: true }))).toBe('Ziel fehlt');
    expect([trip(crew), trip({ external_company: 'Huber', times_missing: true }), trip({ ...crew, status: 'disponiert' })].map(missingText)).toEqual(['Uhrzeiten fehlen', 'Uhrzeiten fehlen', null]);
    expect(barState(trip({ status: 'disponiert' })).label).toBe('Geplant');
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

  it('teilt in der Ansicht „Fahrer 2“ immer Fahrer 2 ein', () => {
    const one = trip({ id: 'eins', driver_id: 'd1', driver: 'Bauer', date_from: '2027-05-11' });
    const two = trip({ id: 'zwei', driver_id: 'd1', driver2_id: 'd2' });
    expect(dropChange(one, 'drivers2', 'd3', null)).toEqual({ change: { driver2_id: 'd3' } });
    expect(dropChange(one, 'drivers2', 'd3', 'd1')).toEqual({ change: { driver2_id: 'd3' } });
    expect(dropChange(two, 'drivers2', 'd3', 'd1')).toEqual({ change: { driver2_id: 'd3' } });
    expect(Object.keys(dropChange(one, 'drivers2', 'd1', null) ?? {})).toEqual([]);
    expect(dropChange(trip(), 'drivers2', 'd3', EXTERNAL_ROW)).toEqual({ error: 'Bitte zuerst Fahrer 1 einteilen.' });
    // Unter „Fahrer“ bleibt es bei Fahrer 1, ohne Rückfrage
    expect(dropChange(one, 'drivers', 'd3', 'd1')).toEqual({ change: { driver_id: 'd3' } });
    const b = board({ trips: [one, two, trip({ id: 'früh', driver_id: 'd2' }), trip({ id: 'offen' }), trip({ id: 'zu', driver_id: 'd1', locked: true })] });
    expect(withoutDriver2(b).map((t) => t.id)).toEqual(['früh', 'eins']);
    expect(boardRows(b, 'drivers2')).toEqual(boardRows(b, 'drivers'));
  });

  it('meldet einen fehlenden Fahrer 2 nie: Er ist freiwillig', () => {
    const t = trip({ status: 'disponiert', vehicle_id: 'v1', vehicle: 'B-01', driver_id: 'd1', driver: 'Bauer' });
    expect(missingText({ ...t, status: 'entwurf' })).toBeNull();
    expect(openTrips(board({ trips: [t] }))).toEqual([]);
    expect(barState(t).label).toBe('Geplant');
    expect([t, { ...t, driver2_id: 'd2' }, { ...t, driver_id: null }, { ...t, locked: true }].map(canAddDriver2)).toEqual([true, false, false, false]);
    expect(barPartners(t, 'vehicles', 'v1')).toEqual(['Bauer']);
    expect(barPartners(t, 'drivers', 'd1')).toEqual(['B-01']);
  });

  it('zeigt einen Konflikt nur in der Ansicht, in der er liegt', () => {
    const busy = { field: 'vehicle', state: 'busy', day: '2027-05-12' } as const;
    const tight = { field: 'vehicle', state: 'tight', day: '2027-05-10' } as const;
    const absent = { field: 'driver2', state: 'absent', day: '2027-05-12' } as const;
    const a = trip({ id: 'a', vehicle_id: 'v1', driver_id: 'd1', driver2_id: 'd2', conflicts: [tight, busy, absent] });
    const b = board({ trips: [a, trip({ id: 'b', vehicle_id: 'v1', conflicts: [busy, { ...busy, day: '2027-05-14' }] }), trip({ id: 'c', vehicle_id: 'v2', conflicts: [tight] })] });
    const texts = (view: 'vehicles' | 'drivers') => boardRows(b, view).map((r) => rowConflicts(r, view).map((c) => c.text));
    expect(texts('vehicles')).toEqual([['Überschneidung 12.05. +1'], ['Knapp 10.05.']]);
    expect(rowConflicts(boardRows(b, 'vehicles')[0], 'vehicles')[0].stops.map((s) => [s.day, s.trip.id])).toEqual([['2027-05-12', 'a'], ['2027-05-14', 'b']]);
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
