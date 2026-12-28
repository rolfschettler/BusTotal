import { TripLeg } from '../../core/trip-order.service';
import { momentParts } from '../../shared/moment-field.component';
import { fromLocalInput, toLocalInput } from './trip-order-time';

/** Eine Strecke im Formular: Bereitstellungsort, Ziel, Von und Bis als Tage, darunter nur Uhrzeiten "HH:MM". */
export interface LegForm {
  id: string;
  pickup: string;
  destination: string;
  from: string;
  to: string;
  start: string;
  staging: string;
  departure: string;
  /** Ankunft am Ziel, meist nur geschätzt */
  arrival: string;
  /** Abfahrt zur Rückfahrt der Gäste und wo sie aussteigen (leer: am Bereitstellungsort) */
  returning: string;
  returnPlace: string;
  /** Ankunft der Gäste nach der Rückfahrt, meist nur geschätzt */
  returnArrival: string;
  end: string;
}

/** Zeitpunkte "JJJJ-MM-TTTHH:MM" in der Zeit des Browsers, leer ohne Uhrzeit */
export interface LegMoments {
  starts_at: string;
  staging_at: string;
  departure_at: string;
  arrival_at: string;
  return_at: string;
  return_arrival_at: string;
  ends_at: string;
}

type SavedLeg = Pick<TripLeg, 'id' | 'pickup_place' | 'destination' | 'date_from' | 'date_to' | 'from_depot' | 'starts_at' | 'staging_at' | 'departure_at' | 'arrival_at' | 'return_place' | 'return_at' | 'return_arrival_at' | 'ends_at'>;

export function legForm(l: SavedLeg): LegForm {
  const at = (iso: string | null) => momentParts(toLocalInput(iso));
  return {
    id: l.id,
    pickup: l.pickup_place ?? '',
    destination: l.destination ?? '',
    from: at(l.starts_at).date || (l.date_from ?? ''),
    to: at(l.ends_at).date || (l.date_to ?? l.date_from ?? ''),
    start: at(l.starts_at).time,
    staging: at(l.staging_at).time,
    departure: at(l.departure_at).time,
    arrival: at(l.arrival_at).time,
    returning: at(l.return_at).time,
    returnPlace: l.return_place ?? '',
    returnArrival: at(l.return_arrival_at).time,
    end: at(l.ends_at).time,
  };
}

/** `days` Tage weiter; mittags gerechnet, damit die Zeitumstellung nichts verschiebt */
function shift(day: string, days: number): string {
  const d = new Date(`${day}T12:00`);
  d.setDate(d.getDate() + days);
  return momentParts(toLocalInput(d.toISOString())).date;
}

/**
 * Aus Tagen und Uhrzeiten werden Zeitpunkte. Bereitstellung, Abfahrt beim Kunden und Ankunft am Ziel gehören zum Von-Tag; liegt ihre Uhrzeit vor der
 * vorherigen, ist es der nächste Tag. Dasselbe gilt für das Ende, wenn Von und Bis derselbe Tag sind. Eine gespeicherte Zeit an einem
 * anderen Tag bleibt dort, solange Tag und Uhrzeiten unverändert sind. Die Rückfahrt der Gäste liegt am Tag des Endes oder, wenn ihre
 * Uhrzeit später ist, am Tag davor. Sie beginnt nie vor der Hinfahrt, und die Gäste kommen nie an, bevor sie losgefahren sind: Dann ist es der
 * nächste Tag. Ob das Ende dazu passt, prüft endError().
 */
export function legMoments(f: LegForm, saved: SavedLeg): LegMoments {
  const was = legForm(saved);
  const at = (day: string, time: string) => (day && time ? `${day}T${time}` : '');
  const starts_at = at(f.from, f.start);
  const keep = (time: 'staging' | 'departure' | 'arrival', iso: string | null) =>
    iso && f.from === was.from && f.start === was.start && f[time] === was[time] ? toLocalInput(iso) : null;
  const after = (time: string, previous: string) => {
    const same = at(f.from, time);
    return same && previous && same < previous ? at(shift(f.from, 1), time) : same;
  };
  // Steht der Bus schon am Ziel, steigen die Gäste vor der Abfahrt ein: Eine spätere Uhrzeit liegt dann am Vortag
  const staging_at = keep('staging', saved.staging_at)
    ?? (saved.from_depot ? after(f.staging, starts_at) : starts_at && f.staging > f.start ? at(shift(f.from, -1), f.staging) : at(f.from, f.staging));
  const departure_at = keep('departure', saved.departure_at) ?? after(f.departure, staging_at || starts_at);
  const arrival_at = keep('arrival', saved.arrival_at) ?? after(f.arrival, departure_at || (saved.from_depot ? staging_at : '') || starts_at);
  const to = f.to || f.from;
  const ends_at = to === f.from && f.start && f.end && f.end < f.start ? at(shift(to, 1), f.end) : at(to, f.end);
  const beforeEnd = (key: 'returning' | 'returnArrival', iso: string | null) => {
    const time = f[key];
    if (iso && (['from', 'to', 'start', 'end', key] as const).every((k) => f[k] === was[k])) return toLocalInput(iso);
    const same = at(momentParts(ends_at).date || to, time);
    if (same && ends_at && same > ends_at) return at(shift(momentParts(ends_at).date, -1), time);
    return same && !ends_at && to === f.from && f.start && time < f.start ? at(shift(to, 1), time) : same;
  };
  const notBefore = (moment: string, previous: string) => {
    const { date, time } = momentParts(moment);
    return moment && previous && moment < previous ? at(shift(date, 1), time) : moment;
  };
  const return_at = notBefore(beforeEnd('returning', saved.return_at), arrival_at || departure_at || starts_at);
  const return_arrival_at = notBefore(beforeEnd('returnArrival', saved.return_arrival_at), return_at);
  return { starts_at, staging_at, departure_at, arrival_at, return_at, return_arrival_at, ends_at };
}

/** Ist der Bus zurück, bevor die Gäste angekommen oder losgefahren sind? Dann ist die Rückkehr zu früh eingetragen. */
export function endError(m: LegMoments): string {
  const time = (moment: string) => momentParts(moment).time;
  if (!m.ends_at) return '';
  if (m.return_arrival_at > m.ends_at) return `Die Gäste kommen erst um ${time(m.return_arrival_at)} Uhr an, der Bus kann nicht schon um ${time(m.ends_at)} Uhr zurück sein. Bitte eine spätere Rückkehr eintragen.`;
  return m.return_at > m.ends_at ? `Die Rückfahrt beginnt erst um ${time(m.return_at)} Uhr, der Bus kann nicht schon um ${time(m.ends_at)} Uhr zurück sein. Bitte eine spätere Rückkehr eintragen.` : '';
}

/** Nur wenn eine Zeit nicht am erwarteten Tag liegt: „am 11.05.2027“ */
export function otherDay(moment: string, expected: string): string {
  const { date } = momentParts(moment);
  return date && expected && date !== expected ? `am ${date.split('-').reverse().join('.')}` : '';
}

/** Strecke für den Server: Zeitpunkte in UTC, die Tage auch ohne Uhrzeit */
export function legInput(f: LegForm, saved: SavedLeg) {
  const m = legMoments(f, saved);
  return {
    id: f.id, pickup_place: f.pickup.trim() || null, destination: f.destination.trim() || null, date_from: f.from || null, date_to: f.to || f.from || null,
    starts_at: fromLocalInput(m.starts_at), staging_at: fromLocalInput(m.staging_at), departure_at: fromLocalInput(m.departure_at),
    arrival_at: fromLocalInput(m.arrival_at), return_at: fromLocalInput(m.return_at), return_arrival_at: fromLocalInput(m.return_arrival_at), return_place: f.returnPlace.trim() || null, ends_at: fromLocalInput(m.ends_at),
  };
}
