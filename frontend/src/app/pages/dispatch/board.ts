import { Board, BoardAway, BoardConflict, BoardLeg, BoardTrip, TripOrderInput } from '../../core/trip-order.service';

/** `drivers2` zeigt dieselben Zeilen wie `drivers`, aber wer hier eine Fahrt ablegt, teilt Fahrer 2 ein. */
export type BoardView = 'vehicles' | 'drivers' | 'drivers2';
/** Tag: ein Tag mit Uhrzeiten, die Balken in echter Länge. Monat: ein Kalendermonat, je Tag eine Spalte. */
export type BoardMode = 'day' | 'month';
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

/** Der Erste des Monats, in dem der Tag liegt; `offset` Monate davor oder danach */
export function monthStart(day: string, offset = 0): string {
  const [y, m] = day.split('-').map(Number);
  return new Date(Date.UTC(y, m - 1 + offset, 1)).toISOString().slice(0, 10);
}

/** Letzter Tag des Monats */
export function monthEnd(day: string): string {
  return addDays(monthStart(day, 1), -1);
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

/** Alle Tage von `from` bis `to`, beide eingeschlossen */
export function boardDays(from: string, to: string): BoardDay[] {
  return Array.from({ length: dayDiff(from, to) + 1 }, (_, i) => {
    const day = addDays(from, i);
    return { day, weekend: [0, 6].includes(new Date(`${day}T00:00:00Z`).getUTCDay()) };
  });
}

// ---------- Zeilen und Balken ----------

export interface BoardBar {
  key: string;
  trip: BoardTrip | null;
  /** Der Fahrer ist abwesend oder der Bus gesperrt */
  absence: BoardAway | null;
  /** Der Bus wartet nach dieser Fahrt am Ziel, bis zur nächsten */
  waiting: BoardTrip | null;
  /** erste Tagesspalte, ab 0 */
  start: number;
  /** Zahl der Tage */
  span: number;
  /** Platz untereinander, ab 0 */
  lane: number;
  /** begann vor dem ersten bzw. endet nach dem letzten Tag der Tafel */
  before: boolean;
  after: boolean;
  /** nur in der Tagesansicht: Lage auf der Uhrzeitachse */
  hours: BarHours | null;
}

/** Lage eines Balkens am Tag, in Prozent von 24 Stunden */
export interface BarHours {
  left: number;
  width: number;
  /** Abfahrt oder Rückkehr ist nicht bekannt: Der Balken füllt den Tag, weil niemand weiß, wann der Bus frei ist */
  untimed: boolean;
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
    const absences = view === 'vehicles' ? board.blocks.filter((b) => b.vehicle_id === r.id) : board.absences.filter((a) => a.driver_id === r.id);
    return { ...r, ...placeBars(board, trips, absences) };
  });
  const external = dated.filter((t) => t.external_company && (view === 'vehicles' || !t.driver_id));
  if (external.length) {
    rows.push({ id: EXTERNAL_ROW, name: 'Fremdunternehmer', detail: '', archived: false, ...placeBars(board, external, []) });
  }
  return rows;
}

/** Die sichtbaren Tage eines Zeitraums auf der Tafel; null, wenn er ganz außerhalb liegt */
export function daySpan(board: Pick<Board, 'from' | 'to'>, from: string, to: string): Pick<BoardBar, 'start' | 'span' | 'before' | 'after'> | null {
  const last = dayDiff(board.from, board.to);
  const first = dayDiff(board.from, from);
  const end = dayDiff(board.from, to);
  if (end < 0 || first > last) return null;
  const start = Math.max(0, first);
  return { start, span: Math.min(last, end) - start + 1, before: first < 0, after: end > last };
}

const DAY_MINUTES = 24 * 60;

export function isDayBoard(board: Pick<Board, 'from' | 'to'>): boolean {
  return board.from === board.to;
}

function minutes(time: string): number {
  const [h, m] = time.split(':').map(Number);
  return h * 60 + m;
}

/** Wo eine Fahrt an diesem Tag auf der Uhrzeitachse liegt; null, wenn sie ihn nicht berührt */
export function tripHours(day: string, t: BoardTrip): BarHours | null {
  const days = t.date_from ? daySpan({ from: day, to: day }, t.date_from, t.date_to ?? t.date_from) : null;
  if (!days) return null;
  // Mitten in einer mehrtägigen Fahrt ist der Tag sicher belegt, auch ohne Uhrzeiten
  if (t.times_missing || !t.time || !t.time_to) return { left: 0, width: 100, untimed: !(days.before && days.after) };
  const from = days.before ? 0 : minutes(t.time);
  const to = days.after ? DAY_MINUTES : Math.max(from, minutes(t.time_to));
  return { left: (from / DAY_MINUTES) * 100, width: ((to - from) / DAY_MINUTES) * 100, untimed: false };
}

/** Tagesansicht: wie lange der Bus an diesem Tag nach der Fahrt am Ziel wartet. Ohne Uhrzeiten nur an den vollen Tagen dazwischen. */
function waitHours(day: string, t: BoardTrip): BarHours | null {
  const end = t.date_to ?? t.date_from!;
  if (!t.waits || day < end || day > t.waits.date) return null;
  if ((day === end && !t.time_to) || (day === t.waits.date && !t.waits.time)) return null;
  const from = day === end ? minutes(t.time_to!) : 0;
  const to = day === t.waits.date ? minutes(t.waits.time!) : DAY_MINUTES;
  return to > from ? { left: (from / DAY_MINUTES) * 100, width: ((to - from) / DAY_MINUTES) * 100, untimed: false } : null;
}

/** Liegt der Balken ganz oder teilweise in dieser Stunde (0 bis 23)? In ganzen Minuten, weil Prozentwerte nie ganz genau sind. */
export function touchesHour(bar: BarHours, hour: number): boolean {
  const from = Math.round((bar.left / 100) * DAY_MINUTES);
  const to = Math.round(((bar.left + bar.width) / 100) * DAY_MINUTES);
  return (hour + 1) * 60 > from && hour * 60 < to;
}

/** Tagesansicht: Fahrten nacheinander stehen nebeneinander, nur was sich überschneidet, steht untereinander. */
function placeHours(day: string, trips: BoardTrip[], absences: BoardAway[]): { bars: BoardBar[]; lanes: number } {
  const away = absences.flatMap((a, i) => {
    const days = daySpan({ from: day, to: day }, a.start_date, a.end_date);
    return days ? [{ key: `a${i}`, trip: null, absence: a, waiting: null, ...days, hours: { left: 0, width: 100, untimed: false } }] : [];
  });
  const driven = trips.flatMap((t) => {
    const hours = tripHours(day, t);
    const wait = waitHours(day, t);
    return [
      ...(hours ? [{ key: t.id, trip: t, absence: null, waiting: null, ...daySpan({ from: day, to: day }, t.date_from!, t.date_to ?? t.date_from!)!, hours }] : []),
      ...(wait ? [{ key: `w${t.id}`, trip: null, absence: null, waiting: t, start: 0, span: 1, before: day > (t.date_to ?? t.date_from!), after: day < t.waits!.date, hours: wait }] : []),
    ];
  }).sort((a, b) => a.hours.left - b.hours.left);

  const laneEnds: number[] = [];
  const bars = [...away, ...driven].map((bar) => {
    // Kleine Toleranz: Prozentwerte sind nie ganz genau, eine Minute sind 0,07 Prozent
    let lane = laneEnds.findIndex((e) => e <= bar.hours.left + 0.01);
    if (lane < 0) lane = laneEnds.length;
    laneEnds[lane] = bar.hours.left + bar.hours.width;
    return { ...bar, lane };
  });
  return { bars, lanes: Math.max(1, laneEnds.length) };
}

function placeBars(board: Board, trips: BoardTrip[], absences: BoardAway[]): { bars: BoardBar[]; lanes: number } {
  if (isDayBoard(board)) return placeHours(board.from, trips, absences);
  const items = [
    ...absences.map((a, i) => ({ key: `a${i}`, trip: null, absence: a, waiting: null, from: a.start_date, to: a.end_date, time: '' })),
    ...trips.map((t) => ({ key: t.id, trip: t, absence: null, waiting: null, from: t.date_from!, to: t.date_to ?? t.date_from!, time: t.time ?? '' })),
    // Die vollen Tage zwischen zwei Fahrten, an denen der Bus am Ziel wartet
    ...trips.filter((t) => t.waits && addDays(t.date_to ?? t.date_from!, 1) < t.waits.date)
      .map((t) => ({ key: `w${t.id}`, trip: null, absence: null, waiting: t, from: addDays(t.date_to ?? t.date_from!, 1), to: addDays(t.waits!.date, -1), time: '' })),
  ].sort((a, b) => a.from.localeCompare(b.from) || a.time.localeCompare(b.time));

  const laneEnds: number[] = [];
  const bars = items.flatMap(({ key, trip, absence, waiting, from, to }) => {
    const days = daySpan(board, from, to);
    if (!days) return [];
    let lane = laneEnds.findIndex((e) => e < days.start);
    if (lane < 0) lane = laneEnds.length;
    laneEnds[lane] = days.start + days.span - 1;
    return [{ key, trip, absence, waiting, lane, ...days, hours: null }];
  });
  return { bars, lanes: Math.max(1, laneEnds.length) };
}

/** „21.12., 08:00 bis 10:30 Uhr“ oder „10.05. 08:00 bis 12.05. 18:00 Uhr“; ohne Rückkehrzeit nur, was bekannt ist */
export function periodText(t: Pick<BoardTrip, 'date_from' | 'date_to' | 'time' | 'time_to'>, withYear = false): string {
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

// ---------- Reise mit mehreren Strecken: ein Balken, dazwischen Standtage ----------

/** Die Tage des Balkens, an denen der Bus nur am Ziel steht, in Prozent der Balkenbreite. In der Tagesansicht der ganze Tag oder nichts. */
export function standingParts(board: Pick<Board, 'from' | 'to'>, bar: Pick<BoardBar, 'trip' | 'start' | 'span'>): { left: number; width: number }[] {
  const legs = bar.trip?.legs ?? [];
  if (legs.length < 2) return [];
  const parts: { left: number; width: number }[] = [];
  const width = 100 / bar.span;
  for (let i = 0; i < bar.span; i++) {
    const day = addDays(board.from, bar.start + i);
    if (legs.some((l) => l.date_from! <= day && (l.date_to ?? l.date_from!) >= day)) continue;
    const last = parts.at(-1);
    if (last && Math.abs(last.left + last.width - i * width) < 0.01) last.width += width;
    else parts.push({ left: i * width, width });
  }
  return parts;
}

/** Tagesansicht: welche Strecken der Reise an diesem Tag gefahren werden, sonst „Bus steht am Ziel“ */
export function legsOfDay(t: BoardTrip, day: string): string[] {
  if (t.legs.length < 2) return [];
  const today = t.legs.filter((l) => l.date_from! <= day && (l.date_to ?? l.date_from!) >= day);
  if (!today.length) return ['Bus steht am Ziel'];
  return today.map((l) => {
    const from = l.date_from === day ? l.time : null;
    const to = (l.date_to ?? l.date_from) === day ? l.time_to : null;
    return [from && to ? `${from} – ${to}` : from ? `ab ${from}` : to ? `bis ${to}` : null, l.title].filter(Boolean).join(' ');
  });
}

// ---------- Was fehlt noch ----------

/** „Bus und Fahrer fehlen“, dann „Ziel fehlt“ oder „Uhrzeiten fehlen“; null, wenn alles geplant ist. Ohne Datum fehlt zuerst das Datum. Auch einem
 * ausgegebenen Auftrag kann der Bus oder Fahrer wieder entzogen sein. */
export function missingText(t: BoardTrip): string | null {
  if (!t.date_from) return 'Datum fehlt';
  if (!['entwurf', 'ausgegeben'].includes(t.status)) return null;
  if (!t.external_company && !(t.vehicle_id && t.driver_id)) {
    if (!t.vehicle_id && !t.driver_id) return 'Bus und Fahrer fehlen';
    return t.vehicle_id ? 'Fahrer fehlt' : 'Bus fehlt';
  }
  if (t.destination_missing) return t.times_missing ? 'Ziel und Uhrzeiten fehlen' : 'Ziel fehlt';
  return t.times_missing ? 'Uhrzeiten fehlen' : null;
}

/** Platz für einen zweiten Fahrer. Er ist freiwillig: Das ist ein Angebot, kein fehlender Eintrag. */
export function canAddDriver2(t: BoardTrip): boolean {
  return !t.locked && !!t.driver_id && !t.driver2_id;
}

/** Wird hier gefahren, nicht nur nach einer früheren Fahrt am Ziel gewartet */
function inView(board: Board, t: BoardTrip): boolean {
  return !!t.date_from && (t.date_to ?? t.date_from) >= board.from;
}

/** Noch zu planen, früheste zuerst. Fahrten ohne Datum stehen extra (undatedTrips): Für sie gibt es keinen Tag auf der Tafel. */
export function openTrips(board: Board): BoardTrip[] {
  const key = (t: BoardTrip) => `${t.date_from} ${t.time ?? '99'}`;
  return board.trips.filter((t) => inView(board, t) && !t.locked && missingText(t)).sort((a, b) => key(a).localeCompare(key(b)));
}

/** Ansicht „Fahrer 2“: Fahrten, zu denen noch ein zweiter Fahrer kommen könnte, früheste zuerst */
export function withoutDriver2(board: Board): BoardTrip[] {
  const key = (t: BoardTrip) => `${t.date_from} ${t.time ?? '99'}`;
  return board.trips.filter((t) => inView(board, t) && canAddDriver2(t)).sort((a, b) => key(a).localeCompare(key(b)));
}

export function undatedTrips(board: Board): BoardTrip[] {
  return board.trips.filter((t) => !t.date_from && !t.locked);
}

/** Aussehen und Zeichen eines Balkens: nie nur durch Farbe unterschieden */
export function barState(t: BoardTrip): { css: string; icon: string; label: string } {
  if (t.status === 'erledigt') return { css: 'is-done', icon: 'bi-check2-all', label: 'Rückerfasst' };
  const missing = missingText(t);
  if (t.status === 'ausgegeben' && !missing) return { css: 'is-issued', icon: 'bi-send-check', label: 'Ausgegeben' };
  return missing ? { css: 'is-missing-part', icon: 'bi-circle-half', label: missing } : { css: '', icon: 'bi-check2', label: 'Geplant' };
}

/**
 * Tagesansicht: wer oder was noch zur Fahrt gehört, je Zeile eines, damit auch Fahrer 2 in kurzen Balken zu sehen ist. Bei den Bussen
 * beide Fahrer, bei den Fahrern der Bus und der Kollege. Fehlt Bus oder Fahrer 1, steht das zuerst.
 */
export function barPartners(t: BoardTrip, view: BoardView, rowId: string): string[] {
  const missing = missingText(t);
  if (view === 'vehicles') return [t.driver ?? missing, t.driver2].filter((x) => x !== null);
  const colleague = rowId === t.driver_id ? t.driver2 : t.driver;
  return [t.vehicle ?? t.external_company ?? missing, colleague && `mit ${colleague}`].filter((x) => x !== null);
}

// ---------- Terminkonflikte ----------

/**
 * Nur die Konflikte, die in dieser Zeile liegen: in der Ansicht „Busse“ die des Busses, in der Ansicht „Fahrer“ die dieses Fahrers. Ist
 * der Bus doppelt verplant, darf der Fahrer nicht rot werden; darauf weist der Umschalter hin (`clashRows`).
 */
function ownConflicts(t: BoardTrip, view: BoardView, rowId: string): BoardConflict[] {
  return t.conflicts.filter((c) => (view === 'vehicles' ? c.field === 'vehicle' : c.field !== 'vehicle' && (c.field === 'driver' ? t.driver_id : t.driver2_id) === rowId));
}

/** Überschneidung, Abwesenheit oder Bus gesperrt: So kann die Fahrt nicht stattfinden. „Knapp“ und „Uhrzeit prüfen“ sind nur Hinweise. */
const isClash = (c: BoardConflict) => ['busy', 'absent', 'blocked'].includes(c.state);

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

export interface RowConflict {
  css: string;
  text: string;
  /** Je Tag die erste betroffene Fahrt: dorthin führt der Klick auf den Text */
  stops: { day: string; trip: BoardTrip }[];
}

/** Die Konflikte einer Zeile in Worten, z. B. „Überschneidung 21.12.“; Hinweise wie „Knapp“ nur, wenn es keinen echten Konflikt gibt. */
export function rowConflicts(row: BoardRow, view: BoardView): RowConflict[] {
  const all = row.bars.flatMap(({ trip }) => (trip ? ownConflicts(trip, view, row.id).map((c) => ({ ...c, trip })) : []));
  const clashes = all.filter(isClash);
  const shown = (clashes.length ? clashes : all).sort((a, b) => a.day.localeCompare(b.day));
  return [...new Set(shown.map((c) => c.state))].map((state) => {
    const stops = shown.filter((c) => c.state === state).filter((c, i, list) => list.findIndex((o) => o.day === c.day) === i).map(({ day, trip }) => ({ day, trip }));
    const [, m, d] = stops[0].day.split('-');
    const label = { busy: 'Überschneidung', absent: 'Abwesend', blocked: 'Gesperrt', tight: 'Knapp', same_day: 'Uhrzeit prüfen' }[state];
    return { css: clashes.length ? 'board-clash' : 'step-todo', text: `${label} ${d}.${m}.${stops.length > 1 ? ` +${stops.length - 1}` : ''}`, stops };
  });
}

// ---------- Ziehen ----------

export type AssignmentChange = Partial<Pick<TripOrderInput, 'vehicle_id' | 'driver_id' | 'driver2_id' | 'legs'>>;

/**
 * Was das Ablegen einer Fahrt auf einer Zeile ändert. `from` ist die Zeile, aus der der Balken stammt (null: aus der Liste): Nur so
 * ist klar, ob Fahrer 1 oder Fahrer 2 gemeint ist. In der Ansicht
 * „Fahrer 2“ ist es immer Fahrer 2. null heißt: nichts zu tun.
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
  if (view === 'drivers2') return trip.driver_id ? { change: { driver2_id: target } } : { error: 'Bitte zuerst Fahrer 1 einteilen.' };
  return { change: from !== null && from === trip.driver2_id ? { driver2_id: target } : { driver_id: target } };
}
