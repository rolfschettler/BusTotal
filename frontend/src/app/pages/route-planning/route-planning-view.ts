import { RouteLeg, RouteRequest, RouteResult, ScheduleEvent } from '../../core/route.service';

/**
 * Reine Hilfsfunktionen der Streckenplanung (kein Angular): Zeiten und Strecken lesbar machen, Halte umsortieren,
 * die Anfrage an den Server bauen. Getrennt von der Seite, damit sie sich ohne Browser testen lassen (route-planning-view.spec.ts).
 */

/** Ein Halt in der Eingabeliste. */
export interface PlannedStop {
  /** nur zur Wiedererkennung in der Liste (track) */
  key: number;
  label: string;
  lat: number;
  lon: number;
  dwell_minutes: number;
  driver_free: boolean;
  /** Zwischenhalt (Über): darf bei der Optimierung umgestellt werden */
  movable?: boolean;
}

export interface Place {
  label: string;
  lat: number;
  lon: number;
}

/** Ein Ort der Eingabe (Von, Über oder Nach) mit Aufenthalt. `place` ist null, solange noch nichts gewählt ist. */
export interface Waypoint {
  key: number;
  place: Place | null;
  dwell_minutes: number;
  driver_free: boolean;
}

/**
 * Die Halte für die Berechnung in Fahrtreihenfolge: Von, alle gewählten Über-Orte, Nach. Leere Felder fehlen.
 * Mit `roundTrip` kommt am Ende noch einmal der Start dazu (Rückfahrt), aber nur, wenn es mindestens einen weiteren Ort gibt.
 */
export function buildStops(start: Waypoint, via: Waypoint[], end: Waypoint, roundTrip: boolean): PlannedStop[] {
  const stops: PlannedStop[] = [start, ...via, end]
    .filter((w): w is Waypoint & { place: Place } => w.place !== null)
    .map((w) => ({ key: w.key, label: w.place.label, lat: w.place.lat, lon: w.place.lon, dwell_minutes: cleanMinutes(w.dwell_minutes), driver_free: w.driver_free, movable: via.includes(w) }));
  if (roundTrip && start.place && stops.length >= 2) {
    stops.push({ key: -1, label: start.place.label, lat: start.place.lat, lon: start.place.lon, dwell_minutes: 0, driver_free: false });
  }
  return stops;
}

/**
 * Kurze Bezeichnung aus einem Treffer der Ortssuche: die ersten zwei verschiedenen Teile, zum Beispiel
 * "Ulm Hauptbahnhof, Ulm, Baden-Württemberg, Deutschland" → "Ulm Hauptbahnhof, Ulm". Der Zeitplan bleibt so lesbar.
 */
export function shortLabel(label: string): string {
  const parts = label.split(',').map((p) => p.trim()).filter((p) => p !== '');
  const unique = parts.filter((p, i) => parts.indexOf(p) === i);
  return unique.slice(0, 2).join(', ') || label.trim();
}

/** "2 Std. 15 Min.", "45 Min.", "26 Std." – auf ganze Minuten gerundet. */
export function formatDuration(seconds: number): string {
  const total = Math.max(0, Math.round(seconds / 60));
  const h = Math.floor(total / 60);
  const m = total % 60;
  if (h === 0) return `${m} Min.`;
  return m === 0 ? `${h} Std.` : `${h} Std. ${m} Min.`;
}

/** "1.234,5 km" (deutsche Schreibweise, eine Nachkommastelle). */
export function formatKm(meters: number): string {
  return `${(meters / 1000).toLocaleString('de-DE', { minimumFractionDigits: 0, maximumFractionDigits: 1 })} km`;
}

/** Versatz seit Tourbeginn als "+13:45" (Stunden:Minuten), wenn keine Abfahrtszeit gewählt ist. */
export function formatOffset(seconds: number): string {
  const total = Math.floor(Math.max(0, seconds) / 60);
  return `+${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
}

/** Beschreibung eines Ereignisses im Zeitplan, z. B. "Fahrt: München → Ulm". */
export function eventTitle(e: ScheduleEvent, legs: RouteLeg[]): string {
  const leg = e.leg !== null ? legs[e.leg] : undefined;
  switch (e.type) {
    case 'drive':
      return leg ? `Fahrt: ${leg.from.label} → ${leg.to.label}${leg.empty ? ' (Leerfahrt)' : ''}` : 'Fahrt';
    case 'break':
      return 'Pause';
    case 'rest':
      return 'Tagesruhezeit';
    case 'stop':
      if (!leg) return `Arbeit am Start${legs[0] ? ` (${legs[0].from.label})` : ''}`;
      return `Halt: ${leg.to.label}${e.driver_free ? ' (Fahrer frei)' : ''}`;
  }
}

/** Neue Liste mit dem Eintrag an Position `index` um `delta` Plätze verschoben (nach oben: -1). Außerhalb der Liste: unverändert. */
export function moveItem<T>(list: readonly T[], index: number, delta: number): T[] {
  const target = index + delta;
  if (index < 0 || index >= list.length || target < 0 || target >= list.length) return [...list];
  const copy = [...list];
  const [item] = copy.splice(index, 1);
  copy.splice(target, 0, item);
  return copy;
}

/** Reicht die Eingabe für eine Berechnung? Wie auf dem Server: mindestens zwei Orte, Anfahrt und Rückfahrt zum Betriebshof zählen mit. */
export function canCalculate(stopCount: number, hasDepot: boolean, returnToDepot: boolean, fromDepot = true): boolean {
  return stopCount + (hasDepot ? Number(fromDepot) + Number(returnToDepot) : 0) >= 2;
}

/** Längster Aufenthalt in Minuten: 30 Tage. Der Bus kann bei einer Reise länger am Ziel stehen. */
export const MAX_STAY = 43200;

/** Aufenthalt in Minuten, ganzzahlig und höchstens 30 Tage (der Server lehnt alles andere ab). */
export function cleanMinutes(value: unknown): number {
  const n = Math.round(Number(value));
  return Number.isFinite(n) ? Math.min(MAX_STAY, Math.max(0, n)) : 0;
}

export interface PlanInput {
  stops: PlannedStop[];
  depot: Place | null;
  returnToDepot: boolean;
  /** Anfahrt vom Betriebshof zum ersten Halt (Vorgabe: ja) */
  fromDepot?: boolean;
  vehicleId: string;
  /** Wert eines datetime-local-Feldes ("2027-03-01T06:00", Ortszeit des Browsers) oder leer */
  startAt: string;
  extendedDays: number;
  /** Reihenfolge der Zwischenhalte optimieren */
  optimize?: boolean;
}

/** Die Anfrage an den Server. Die Abfahrtszeit geht mit Zeitzone (aus der Ortszeit des Browsers) hinaus. */
export function toRequest(input: PlanInput): RouteRequest {
  const request: RouteRequest = {
    stops: input.stops.map((s) => ({
      lat: s.lat,
      lon: s.lon,
      label: s.label,
      dwell_minutes: cleanMinutes(s.dwell_minutes),
      driver_free: s.driver_free,
      movable: s.movable ?? false,
    })),
    extended_days: input.extendedDays,
  };
  if (input.depot) {
    request.depot = { lat: input.depot.lat, lon: input.depot.lon, label: input.depot.label };
    request.from_depot = input.fromDepot ?? true;
    request.return_to_depot = input.returnToDepot;
  }
  if (input.optimize) request.optimize = true;
  if (input.vehicleId) request.vehicle_id = input.vehicleId;
  if (input.startAt) {
    const d = new Date(input.startAt);
    if (!Number.isNaN(d.getTime())) request.start_at = d.toISOString();
  }
  return request;
}

/** Zeit eines Ereignisses: Datum und Uhrzeit (Ortszeit), wenn eine Abfahrt gewählt wurde, sonst der Versatz. */
export function eventTime(e: ScheduleEvent, result: Pick<RouteResult, 'start_at'>): string {
  if (e.start_at && result.start_at) {
    return new Date(e.start_at).toLocaleString('de-DE', { weekday: 'short', day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' });
  }
  return formatOffset(e.start_s);
}

const REGION = /^((Landkreis|Kreis|Bezirk) .+|[A-Z]{2,3}|Slo|Deutschland|Österreich|Schweiz|Italien|Slowenien|Frankreich|Tschechien|Polen|Niederlande|Belgien|Luxemburg|Dänemark|Ungarn|Kroatien|Baden-Württemberg|Bayern|Brandenburg|Hessen|Mecklenburg-Vorpommern|Niedersachsen|Nordrhein-Westfalen|Rheinland-Pfalz|Saarland|Sachsen|Sachsen-Anhalt|Schleswig-Holstein|Thüringen|Vorarlberg|Tirol|Kärnten|Steiermark|Oberösterreich|Niederösterreich|Burgenland)$/;
const ZIP = /^(?:[A-Z]{1,2}-)?\d{4,5}\s+(?=\D)/;
const STREET = /\D\s*\d+\s*[a-z]?([/-]\d+\s*[a-z]?)?$|(straße|strasse|str\.|weg|platz|allee|gasse)$/i;

const labelParts = (label: string) => label.split(',').map((p) => p.trim()).filter((p) => p !== '');

/**
 * Kurzer Ortsname. Bei einer Straße zählt der Ort ("Messering 6, 01067 Dresden" → "Dresden"), ein anderes Ziel behält seinen Namen
 * ("Dom, Regensburg" bleibt). Dieselbe Regel steht im Backend (App\Support\PlaceName).
 */
export function cityOf(label: string): string {
  const [first = '', ...rest] = labelParts(label);
  if (ZIP.test(first)) return first.replace(ZIP, '');
  const zip = rest.find((p) => ZIP.test(p));
  const town = zip ? zip.replace(ZIP, '') : rest[0] ?? '';
  if (STREET.test(first)) return town || first;
  if (!town || (!zip && REGION.test(town)) || STREET.test(town) || first.toLowerCase().includes(town.toLowerCase())) return first;
  return `${first}, ${town}`;
}

/** "Von – Nach"; liegen zwei Adressen im selben Ort, unterscheiden sie die Straßen: "Messering 6 – Hauptstraße 1, Dresden" */
function routeTitle(from: string, to: string): string {
  const [a, b] = [cityOf(from), cityOf(to)];
  const [streetA, streetB] = [labelParts(from)[0], labelParts(to)[0]];
  return a === b && streetA !== streetB ? `${streetA} – ${streetB}, ${a}` : `${a} – ${b}`;
}

/**
 * Vorschlag für den Namen einer Tour und den Betreff eines Angebots: "Von – Nach" der Fahrt mit Fahrgästen (Leerfahrten zählen
 * nicht). Gibt es keine Fahrt mit Fahrgästen (Betriebshof → Halt → Betriebshof), nennen die Halte die Tour, zum Beispiel "Ulm".
 */
export function tourTitle(legs: RouteLeg[], stops: { label: string }[] = []): string {
  const loaded = legs.filter((l) => !l.empty);
  // Hin und zurück: Das Ziel ist der letzte Halt vor dem Rückweg, sonst hieße die Fahrt „Dresden – Dresden“
  if (loaded.length > 1 && loaded[0].from.label === loaded[loaded.length - 1].to.label) return routeTitle(loaded[0].from.label, loaded[loaded.length - 1].from.label);
  if (loaded.length) return routeTitle(loaded[0].from.label, loaded[loaded.length - 1].to.label);
  const names = stops.map((s) => cityOf(s.label)).filter((n, i, all) => n !== '' && all.indexOf(n) === i);
  return names.join(' – ');
}

/**
 * Das Ergebnis, wie es im Tour-Archiv liegt: ohne Linienzug (der liegt getrennt), ohne Abfahrtszeit und ohne Fahrzeug. Eine Tour ist
 * eine Vorlage für spätere Fahrten, der Termin und das Fahrzeug der Planung gehören nicht dazu.
 */
export function storableRoute(r: RouteResult): Omit<RouteResult, 'geometry'> {
  const { geometry: _line, ...rest } = r;
  return {
    ...rest,
    start_at: null,
    end_at: null,
    vehicle: null,
    vehicle_cost: null,
    schedule: r.schedule.map(({ start_at: _s, end_at: _e, ...event }) => event),
  };
}

/**
 * Das gespeicherte Ergebnis wieder zusammensetzen (Zeitplan, Strecke und Linienzug aus dem Archiv). Die Strecke einer Reise kennt ihre
 * Abfahrt (`startAt`, Ortszeit): Dann zeigt der Zeitplan wieder Tag und Uhrzeit.
 */
export function restoredResult(route: Omit<RouteResult, 'geometry'>, geometry: [number, number][] | null | undefined, startAt = ''): RouteResult {
  const start = startAt ? new Date(startAt).getTime() : NaN;
  const back = { ...route, geometry: geometry ?? [] };
  if (Number.isNaN(start)) return back;
  const at = (seconds: number) => new Date(start + seconds * 1000).toISOString();
  return {
    ...back,
    start_at: at(0),
    end_at: at(route.elapsed_s),
    schedule: route.schedule.map((e) => ({ ...e, start_at: at(e.start_s), end_at: at(e.start_s + e.duration_s) })),
  };
}

/** Eine Richtung einer Reise hin und zurück; ohne Abfahrtszeit bleiben die Zeiten leer */
export interface Direction {
  label: 'Hinfahrt' | 'Rückfahrt';
  from: string;
  to: string;
  depart: Date | null;
  arrive: Date | null;
}

/** Hinfahrt und Rückfahrt einzeln, mit den Zeiten der Gäste (ohne die Leerfahrten). `places`: Zahl der Halte ohne den Start am Ende. */
export function directions(from: string, to: string, places: number, r: Pick<RouteResult, 'start_at' | 'legs' | 'schedule'> | null): Direction[] {
  const first = r?.legs[0]?.empty ? 1 : 0;
  const goal = first + places - 2;
  const at = (leg: number, end: boolean): Date | null => {
    const drives = r?.start_at ? r.schedule.filter((e) => e.type === 'drive' && e.leg === leg) : [];
    const e = end ? drives[drives.length - 1] : drives[0];
    return e ? new Date(new Date(r!.start_at!).getTime() + (e.start_s + (end ? e.duration_s : 0)) * 1000) : null;
  };
  return [
    { label: 'Hinfahrt', from, to, depart: at(first, false), arrive: at(goal, true) },
    { label: 'Rückfahrt', from: to, to: from, depart: at(goal + 1, false), arrive: at(goal + 1, true) },
  ];
}
