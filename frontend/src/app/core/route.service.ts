import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Observable, map, of } from 'rxjs';
import { shortLabel } from '../pages/route-planning/route-planning-view';

/** Treffer der Ortssuche. */
export interface GeoHit {
  label: string;
  lat: number;
  lon: number;
  postal_code: string | null;
  city: string | null;
  country: string | null;
}

/** Entscheidung des Servers zu einem Ortstext (PlaceMatcher): Nur ein eindeutiger Ort wird übernommen, sonst wählt der Benutzer. */
export interface GeoMatch {
  status: 'unique' | 'ambiguous' | 'not_found';
  place: GeoHit | null;
  /** Treffer zur Wahl (nur bei „ambiguous“) */
  options: GeoHit[];
  reason: string | null;
  /** Was zu tun ist, für die Meldung am Feld */
  message: string;
}

export interface PlaceInput {
  lat: number;
  lon: number;
  label?: string | null;
}

export interface StopInput extends PlaceInput {
  /** Aufenthalt am Halt in Minuten */
  dwell_minutes?: number;
  /** Der Fahrer hat in dieser Zeit frei (zählt ab 45 Minuten als Pause, ab 11 Stunden als Ruhezeit). */
  driver_free?: boolean;
  /** Zwischenhalt: Die Optimierung darf seinen Platz in der Reihenfolge bestimmen (Von und Nach bleiben stehen). */
  movable?: boolean;
}

export interface RouteRequest {
  stops: StopInput[];
  depot?: PlaceInput | null;
  /** false: keine Anfahrt vom Betriebshof, die Fahrt beginnt beim ersten Halt */
  from_depot?: boolean;
  return_to_depot?: boolean;
  vehicle_id?: string | null;
  /** ISO 8601 */
  start_at?: string | null;
  extended_days?: number;
  /** Reihenfolge der Zwischenhalte nach kürzester Fahrzeit ordnen (Rundreiseproblem) */
  optimize?: boolean;
}

export interface RoutePlace {
  label: string;
  lat: number;
  lon: number;
}

export interface RouteLeg {
  from: RoutePlace;
  to: RoutePlace;
  distance_m: number;
  duration_s: number;
  /** Leerfahrt: der Abschnitt beginnt oder endet im Betriebshof */
  empty: boolean;
}

export type ScheduleType = 'drive' | 'break' | 'stop' | 'rest';

export interface ScheduleEvent {
  type: ScheduleType;
  /** Sekunden seit Beginn der Tour */
  start_s: number;
  duration_s: number;
  /** Index des Abschnitts (null: Arbeit am Start) */
  leg: number | null;
  /** Tagesabschnitt, ab 1 */
  day: number;
  driver_free?: boolean;
  start_at?: string;
  end_at?: string;
}

export interface RouteWarning {
  code: string;
  message: string;
}

export interface RouteResult {
  /** Nummern der gesendeten Halte in Fahrtreihenfolge (nach der Optimierung) */
  order: number[];
  /** Die Reihenfolge der Zwischenhalte wurde geändert */
  optimized: boolean;
  distance_m: number;
  empty_distance_m: number;
  loaded_distance_m: number;
  /** reine Lenkzeit */
  drive_s: number;
  /** Gesamtdauer inklusive Pausen, Halten und Ruhezeiten */
  elapsed_s: number;
  days: number;
  legs: RouteLeg[];
  schedule: ScheduleEvent[];
  summary: Record<string, number>;
  warnings: RouteWarning[];
  /** Linienzug für die Karte, [lat, lon] */
  geometry: [number, number][];
  start_at: string | null;
  end_at: string | null;
  vehicle: { id: string; display_name: string; cost_per_km: number | null } | null;
  /** Kilometer mal Kostensatz des Fahrzeugs: nur eine Rechengrundlage */
  vehicle_cost: number | null;
}

/** Ein gefundener Ort für einen eingegebenen Text */
export interface Located {
  label: string;
  lat: number;
  lon: number;
}

/** Was die Ortssuche zu einem Text ergeben hat */
export type LocateResult = { status: 'unique'; place: Located } | { status: 'ambiguous'; options: GeoHit[]; message: string } | { status: 'not_found' };

/**
 * Version im Namen: Ändert sich die Ortssuche, gelten gemerkte Orte der früheren Version nicht mehr. Bis v2 waren es erste Treffer und
 * Auswahlen von Hand, seit v3 nur noch eindeutige Orte.
 */
const LOCATE_CACHE_KEY = 'bustotal.planung.orte.v3';
const OLD_LOCATE_CACHE_KEYS = ['bustotal.planung.orte', 'bustotal.planung.orte.v2'];
/** So lange gilt ein gemerkter Ort (wie der Zwischenspeicher auf dem Server) */
const LOCATE_CACHE_MS = 7 * 86_400_000;
/** Höchstens so viele Texte im Browser merken (die ältesten fallen heraus) */
const LOCATE_CACHE_MAX = 500;

/** Gleiche Eingaben gleich behandeln: Groß-/Kleinschreibung, mehrfache Leerzeichen und Satzzeichen am Ende zählen nicht. */
export function locateKey(text: string): string {
  return text.trim().replace(/\s+/g, ' ').replace(/[ ,.;:-]+$/, '').toLowerCase();
}

interface CachedPlace extends Located {
  at: number;
}

@Injectable({ providedIn: 'root' })
export class RouteService {
  private http = inject(HttpClient);
  /** Text → eindeutiger Ort mit Zeitpunkt. Bleibt im Browser gespeichert: Derselbe Text wird nicht zweimal gesucht. */
  private located = new Map<string, CachedPlace>(this.loadLocated());

  geocode(q: string, limit = 6) {
    const params = new HttpParams().set('q', q).set('limit', limit);
    return this.http.get<{ data: GeoHit[]; match: GeoMatch }>('/api/geocode', { params });
  }

  /**
   * Der Ort zu einem Text, wenn er eindeutig ist, sonst die Treffer zur Wahl. Schon gefundene Texte kommen ohne Anfrage aus dem Speicher
   * des Browsers. Gemerkt werden nur eindeutige Orte: Eine Auswahl von Hand gilt nur in der Planung, in der sie getroffen wurde, und
   * „nichts gefunden“ soll nach einer Korrektur beim Dienst neu gesucht werden.
   */
  locate(text: string): Observable<LocateResult> {
    const key = locateKey(text);
    const hit = this.located.get(key);
    if (hit && this.fresh(hit)) return of({ status: 'unique', place: { label: hit.label, lat: hit.lat, lon: hit.lon } });
    return this.geocode(text.trim(), 1).pipe(
      map(({ match }): LocateResult => {
        if (match.status === 'ambiguous') return { status: 'ambiguous', options: match.options, message: match.message };
        if (!match.place) return { status: 'not_found' };
        const place: Located = { label: shortLabel(match.place.label), lat: match.place.lat, lon: match.place.lon };
        this.remember(key, { ...place, at: Date.now() });
        return { status: 'unique', place };
      }),
    );
  }

  private fresh(p: CachedPlace): boolean {
    return Date.now() - p.at < LOCATE_CACHE_MS;
  }

  private remember(key: string, place: CachedPlace) {
    this.located.delete(key);
    this.located.set(key, place);
    while (this.located.size > LOCATE_CACHE_MAX) this.located.delete(this.located.keys().next().value!);
    try {
      localStorage.setItem(LOCATE_CACHE_KEY, JSON.stringify([...this.located]));
    } catch {
      // Speicher voll oder gesperrt: Dann gilt der Zwischenspeicher nur für diese Sitzung.
    }
  }

  private loadLocated(): [string, CachedPlace][] {
    try {
      OLD_LOCATE_CACHE_KEYS.forEach((k) => localStorage.removeItem(k));
      const raw = JSON.parse(localStorage.getItem(LOCATE_CACHE_KEY) ?? '[]');
      if (!Array.isArray(raw)) return [];
      return raw.filter(
        (e): e is [string, CachedPlace] =>
          Array.isArray(e) && typeof e[0] === 'string' && !!e[1] && typeof e[1].label === 'string' && Number.isFinite(e[1].lat) && Number.isFinite(e[1].lon) && Number.isFinite(e[1].at) && this.fresh(e[1]),
      );
    } catch {
      return [];
    }
  }

  calculate(request: RouteRequest) {
    return this.http.post<RouteResult>('/api/routes/calculate', request);
  }
}
