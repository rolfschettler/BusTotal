import { Board, BoardAbsence, BoardConflict, BoardTrip, TripOrderInput } from '../../core/trip-order.service';

export type BoardView = 'vehicles' | 'drivers';
export const BOARD_DAYS = 14;
/** Zeile für Fahrten, die ein anderes Unternehmen fährt */
export const EXTERNAL_ROW = 'fremd';

// ---------- Kalendertage ("JJJJ-MM-TT"), in UTC gerechnet, damit die Zeitumstellung keinen Tag verschluckt ----------

export function addDays(day: string, n: number): string {
  const d = new Date(`${day}T00:00:00Z`);
  d.setUTCDate(d.getUTCDate() + n);
  return d.toISOString().slice(0, 10);
}

function dayDiff(from: string, to: string): number {
  return Math.round((Date.parse(`${to}T00:00:00Z`) - Date.parse(`${from}T00:00:00Z`)) / 86_400_000);
}

/** Montag der Woche, in der der Tag liegt */
export function mondayOf(day: string): string {
  return addDays(day, -((new Date(`${day}T00:00:00Z`).getUTCDay() + 6) % 7));
}

/** Heute in der Zeit des Browsers */
export function today(now = new Date()): string {
  const p = (n: number) => String(n).padStart(2, '0');
  return `${now.getFullYear()}-${p(now.getMonth() + 1)}-${p(now.getDate())}`;
}

export interface BoardDay {
  day: string;
  weekend: boolean;
}

export function boardDays(from: string, count = BOARD_DAYS): BoardDay[] {
  return Array.from({ length: count }, (_, i) => {
    const day = addDays(from, i);
    return { day, weekend: [0, 6].includes(new Date(`${day}T00:00:00Z`).getUTCDay()) };
  });
}

// ---------- Zeilen und Balken ----------

export interface BoardBar {
  key: string;
  trip: BoardTrip | null;
  absence: BoardAbsence | null;
  /** erste Tagesspalte, ab 0 */
  start: number;
  /** Zahl der Tage */
  span: number;
  /** Platz untereinander, ab 0 */
  lane: number;
  /** begann vor dem ersten bzw. endet nach dem letzten Tag der Tafel */
  before: boolean;
  after: boolean;
}

export interface BoardRow {
  id: string;
  name: string;
  detail: string;
  archived: boolean;
  bars: BoardBar[];
  lanes: number;
}

/** Je Bus oder Fahrer eine Zeile. Was sich überschneidet, steht untereinander und verdeckt sich nie. */
export function boardRows(board: Board, view: BoardView): BoardRow[] {
  const dated = board.trips.filter((t) => t.date_from);
  const resources = (view === 'vehicles' ? board.vehicles : board.drivers) ?? [];
  const rows = resources.map((r) => {
    const trips = dated.filter((t) => (view === 'vehicles' ? t.vehicle_id === r.id : t.driver_id === r.id || t.driver2_id === r.id));
    const absences = view === 'drivers' ? board.absences.filter((a) => a.driver_id === r.id) : [];
    return { ...r, ...placeBars(board, trips, absences) };
  });
  const external = dated.filter((t) => t.external_company && (view === 'vehicles' || !t.driver_id));
  if (external.length) {
    rows.push({ id: EXTERNAL_ROW, name: 'Fremdunternehmer', detail: '', archived: false, ...placeBars(board, external, []) });
  }
  return rows;
}

/** Die sichtbaren Tage eines Zeitraums auf der Tafel; null, wenn er ganz außerhalb liegt */
export function daySpan(board: Board, from: string, to: string): Pick<BoardBar, 'start' | 'span' | 'before' | 'after'> | null {
  const last = dayDiff(board.from, board.to);
  const first = dayDiff(board.from, from);
  const end = dayDiff(board.from, to);
  if (end < 0 || first > last) return null;
  const start = Math.max(0, first);
  return { start, span: Math.min(last, end) - start + 1, before: first < 0, after: end > last };
}

function placeBars(board: Board, trips: BoardTrip[], absences: BoardAbsence[]): { bars: BoardBar[]; lanes: number } {
  const items = [
    ...absences.map((a, i) => ({ key: `a${i}`, trip: null, absence: a, from: a.start_date, to: a.end_date, time: '' })),
    ...trips.map((t) => ({ key: t.id, trip: t, absence: null, from: t.date_from!, to: t.date_to ?? t.date_from!, time: t.time ?? '' })),
  ].sort((a, b) => a.from.localeCompare(b.from) || a.time.localeCompare(b.time));

  const laneEnds: number[] = [];
  const bars = items.flatMap(({ key, trip, absence, from, to }) => {
    const days = daySpan(board, from, to);
    if (!days) return [];
    let lane = laneEnds.findIndex((e) => e < days.start);
    if (lane < 0) lane = laneEnds.length;
    laneEnds[lane] = days.start + days.span - 1;
    return [{ key, trip, absence, lane, ...days }];
  });
  return { bars, lanes: Math.max(1, laneEnds.length) };
}

/** „21.12., 08:00 bis 10:30 Uhr“ oder „10.05. 08:00 bis 12.05. 18:00 Uhr“; ohne Rückkehrzeit nur, was bekannt ist */
export function periodText(t: BoardTrip, withYear = false): string {
  if (!t.date_from) return 'Noch kein Datum';
  const day = (iso: string) => {
    const [y, m, d] = iso.split('-');
    return `${d}.${m}.${withYear ? y : ''}`;
  };
  const oneDay = !t.date_to || t.date_to === t.date_from;
  if (t.time && t.time_to) {
    return oneDay ? `${day(t.date_from)}, ${t.time} bis ${t.time_to} Uhr` : `${day(t.date_from)} ${t.time} bis ${day(t.date_to!)} ${t.time_to} Uhr`;
  }
  return day(t.date_from) + (oneDay ? '' : ` – ${day(t.date_to!)}`) + (t.time ? `, ab ${t.time} Uhr` : '');
}

// ---------- Was fehlt noch ----------

/** „Bus und Fahrer fehlen“; null, wenn eingeteilt. Ohne Datum fehlt zuerst das Datum. Auch einem ausgegebenen Auftrag kann der Bus
 * oder Fahrer wieder entzogen sein. */
export function missingText(t: BoardTrip): string | null {
  if (!t.date_from) return 'Datum fehlt';
  if (!['entwurf', 'ausgegeben'].includes(t.status) || t.external_company || (t.vehicle_id && t.driver_id)) return null;
  if (!t.vehicle_id && !t.driver_id) return 'Bus und Fahrer fehlen';
  return t.vehicle_id ? 'Fahrer fehlt' : 'Bus fehlt';
}

/** Noch einzuteilen, früheste zuerst. Fahrten ohne Datum stehen extra (undatedTrips): Für sie gibt es keinen Tag auf der Tafel. */
export function openTrips(board: Board): BoardTrip[] {
  const key = (t: BoardTrip) => `${t.date_from} ${t.time ?? '99'}`;
  return board.trips.filter((t) => t.date_from && !t.locked && missingText(t)).sort((a, b) => key(a).localeCompare(key(b)));
}

export function undatedTrips(board: Board): BoardTrip[] {
  return board.trips.filter((t) => !t.date_from && !t.locked);
}

/** Aussehen und Zeichen eines Balkens: nie nur durch Farbe unterschieden */
export function barState(t: BoardTrip): { css: string; icon: string; label: string } {
  if (t.status === 'erledigt') return { css: 'is-done', icon: 'bi-check2-all', label: 'Erledigt' };
  const missing = missingText(t);
  if (t.status === 'ausgegeben' && !missing) return { css: 'is-issued', icon: 'bi-send-check', label: 'Ausgegeben' };
  return missing ? { css: 'is-missing-part', icon: 'bi-circle-half', label: missing } : { css: '', icon: 'bi-check2', label: 'Eingeteilt' };
}

// ---------- Terminkonflikte ----------

/**
 * Nur die Konflikte, die in dieser Zeile liegen: in der Ansicht „Busse“ die des Busses, in der Ansicht „Fahrer“ die dieses Fahrers. Ist
 * der Bus doppelt verplant, darf der Fahrer nicht rot werden; darauf weist der Umschalter hin (`clashRows`).
 */
function ownConflicts(t: BoardTrip, view: BoardView, rowId: string): BoardConflict[] {
  return t.conflicts.filter((c) => (view === 'vehicles' ? c.field === 'vehicle' : c.field !== 'vehicle' && (c.field === 'driver' ? t.driver_id : t.driver2_id) === rowId));
}

/** Überschneidung oder Abwesenheit: So kann die Fahrt nicht stattfinden. „Knapp“ und „Uhrzeit prüfen“ sind nur Hinweise. */
const isClash = (c: BoardConflict) => c.state === 'busy' || c.state === 'absent';

export function hasClash(t: BoardTrip, view: BoardView, rowId: string): boolean {
  return ownConflicts(t, view, rowId).some(isClash);
}

/** Irgendein Terminkonflikt der Fahrt, auch in der anderen Ansicht: dafür steht das Zeichen am Balken, ohne ihn rot zu färben. */
export function hasAnyClash(t: BoardTrip): boolean {
  return t.conflicts.some(isClash);
}

/** Zahl der Busse oder Fahrer mit Überschneidung oder Abwesenheit, für den Umschalter der Ansicht */
export function clashRows(board: Board, view: BoardView): number {
  return boardRows(board, view).filter((r) => r.bars.some((b) => b.trip && hasClash(b.trip, view, r.id))).length;
}

/** Die Konflikte einer Zeile in Worten, z. B. „Überschneidung 21.12.“; Hinweise wie „Knapp“ nur, wenn es keinen echten Konflikt gibt. */
export function rowConflicts(row: BoardRow, view: BoardView): { css: string; text: string }[] {
  const all = row.bars.flatMap(({ trip }) => (trip ? ownConflicts(trip, view, row.id) : []));
  const clashes = all.filter(isClash);
  const shown = (clashes.length ? clashes : all).sort((a, b) => a.day.localeCompare(b.day));
  return [...new Set(shown.map((c) => c.state))].map((state) => {
    const days = [...new Set(shown.filter((c) => c.state === state).map((c) => c.day))];
    const [, m, d] = days[0].split('-');
    const label = { busy: 'Überschneidung', absent: 'Abwesend', tight: 'Knapp', same_day: 'Uhrzeit prüfen' }[state];
    return { css: clashes.length ? 'board-clash' : 'step-todo', text: `${label} ${d}.${m}.${days.length > 1 ? ` +${days.length - 1}` : ''}` };
  });
}

// ---------- Ziehen ----------

export type AssignmentChange = Partial<Pick<TripOrderInput, 'vehicle_id' | 'driver_id' | 'driver2_id' | 'depot_departure_at' | 'depot_return_at'>>;

/**
 * Was das Ablegen einer Fahrt auf einer Zeile ändert. `from` ist die Zeile, aus der der Balken stammt (null: aus der Liste): Nur so
 * ist klar, ob Fahrer 1 oder Fahrer 2 gemeint ist. null heißt: nichts zu tun.
 */
export function dropChange(trip: BoardTrip, view: BoardView, target: string, from: string | null): { change: AssignmentChange } | { error: string } | null {
  if (target === EXTERNAL_ROW) {
    return from === EXTERNAL_ROW ? null : { error: 'Einen Fremdunternehmer tragen Sie im Fahrtauftrag ein.' };
  }
  if (view === 'vehicles') {
    if (trip.external_company) return { error: `Diese Fahrt fährt ${trip.external_company}. Für einen eigenen Bus nehmen Sie das Unternehmen zuerst im Fahrtauftrag heraus.` };
    return trip.vehicle_id === target ? null : { change: { vehicle_id: target } };
  }
  // Aus der Liste auf den Fahrer, der schon drinsteht: nichts zu ändern, kein Fehler
  if (from === target || (from === null && [trip.driver_id, trip.driver2_id].includes(target))) return null;
  if (trip.driver_id === target || trip.driver2_id === target) return { error: 'Dieser Fahrer ist auf der Fahrt schon eingeteilt.' };
  return { change: from !== null && from === trip.driver2_id ? { driver2_id: target } : { driver_id: target } };
}
