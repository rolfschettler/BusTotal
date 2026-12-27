import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Page } from './customer.service';

export type TripOrderStatus = 'entwurf' | 'disponiert' | 'ausgegeben' | 'erledigt';

/** Hinweis zur Zuweisung (nie eine Sperre): `field` sagt, an welchem Feld er hängt. */
export interface TripOrderWarning {
  code: string;
  field: 'vehicle' | 'driver' | 'driver2';
  text: string;
}

/** Zu- oder Ausstieg unterwegs: Art, Ort, Uhrzeit ("HH:MM") und, wenn bekannt, die Personenzahl dort (Text). */
export interface TripOrderBoarding {
  kind: 'zustieg' | 'ausstieg';
  place: string;
  time: string | null;
  passengers: string | null;
}

export type TripStep = 'umplanen' | 'einteilen' | 'ausgeben' | 'erfassen' | 'abrechnen' | 'berechnen' | 'abwarten' | 'zahlung';

/** Was an einem Fahrtauftrag als Nächstes zu tun ist (Regel im Server: TripAttention) */
export interface TripNextStep {
  step: TripStep;
  /** Taste; null: gerade nichts zu tun, die Fahrt wird aber weiter verfolgt */
  label: string | null;
  /** warum, z. B. „Bus und Fahrer fehlen“ */
  text: string;
  /** dringend: beginnt in den nächsten 7 Tagen, ist schon vorbei oder die Zahlung ist überfällig */
  soon: boolean;
  /** Rechnung, um die es geht; gibt es noch keine, der Auftrag dazu */
  document_id?: string | null;
}

/** Bezeichnungen für Beginn und Ende des Einsatzes: Bei einer Fahrt vor Ort steht der Bus am Ziel, nicht am Betriebshof. */
export interface TripLabels {
  /** „Abfahrt Betriebshof“, „Abfahrt am Ziel“ oder „Abfahrt“ */
  start: string;
  /** „Rückkehr Betriebshof“, „Ankunft am Ziel“ oder „Ende der Fahrt“ */
  end: string;
  /** Erster und letzter Halt; leer am Betriebshof und ohne geplante Route */
  start_place: string;
  end_place: string;
  /** Beides für einen Satz: „Es fehlen noch …“ */
  missing: string;
}

/** Eine Strecke desselben Busses in einer Reise */
export interface TripLeg {
  id: string;
  kind_label: string;
  title: string;
  date_from: string | null;
  date_to: string | null;
  /** Bus oder Fremdunternehmer */
  vehicle: string | null;
  driver: string | null;
  driver2: string | null;
  status: TripOrderStatus;
  locked: boolean;
  /** Der Bus fährt zwischen dieser und der gezeigten Strecke nicht nach Hause: Beide werden zusammen eingeteilt */
  in_chain: boolean;
  /** Bleibt der Bus bis zur nächsten Strecke am Ziel? null nach der letzten */
  stays_after: boolean | null;
  stay_editable: boolean;
}

/** Für wen eine Einteilung gilt: nur dieser Auftrag, der Eintrag der Plantafel oder alle Strecken, zwischen denen der Bus am Ziel bleibt */
export type TripScope = 'leg' | 'unit' | 'chain';

export interface TripOrder {
  id: string;
  number: string | null;
  status: TripOrderStatus;
  status_label: string;
  title: string;
  vehicle_type: string | null;
  vehicle_type_label: string | null;
  bus_no: number;
  journey_id: string | null;
  document_id: string | null;
  customer: { id: string; customer_number: string; display_name: string; company_name?: string | null; first_name?: string | null; last_name?: string | null; postal_code?: string | null; city?: string | null } | null;
  date_from: string | null;
  date_to: string | null;
  /** Beginnt und endet der Einsatz am Betriebshof? Sonst steht der Bus vorher oder nachher am Ziel der Reise. */
  starts_at_depot: boolean;
  ends_at_depot: boolean;
  labels: TripLabels;
  /** Zeitpunkt (UTC, ISO); die Oberfläche zeigt und erfasst ihn in der Zeit des Browsers */
  /** Geplante Zeiten (UTC). Beginn und Ende in Tagen leitet der Server aus Abfahrt und Rückkehr am Betriebshof ab. */
  depot_departure_at: string | null;
  staging_at: string | null;
  /** Abfahrt beim Kunden */
  departure_at: string | null;
  depot_return_at: string | null;
  /** Personenzahl als Text: „20“ ebenso wie „ca. 20 Pers.“ */
  passengers: string | null;
  /** weitere Zustiegsstellen unterwegs, von Hand erfasst (nur im Einzelabruf vollständig) */
  boardings: TripOrderBoarding[];
  vehicle: { id: string; display_name: string; seats: number | null } | null;
  vehicle_id: string | null;
  external_company: string | null;
  external_plate: string | null;
  driver: { id: string; display_name: string } | null;
  driver_id: string | null;
  driver2: { id: string; display_name: string } | null;
  driver2_id: string | null;
  driver_note: string | null;
  notes: string | null;
  collective_only: boolean;
  /** Netto je Fahrt, nur bei regelmäßigen Fahrten ohne Reise */
  unit_price?: string | null;
  billing_status: string;
  billing_document?: { id: string; number: string | null } | null;
  /** gesetzt, wenn die Reise abgesagt oder die regelmäßige Fahrt gestrichen wurde; der Stand darunter bleibt für die Rücknahme erhalten */
  cancelled_at?: string | null;
  /** nur in der Liste; null: Rechnung bezahlt oder Fahrt abgesagt */
  next_step?: TripNextStep | null;
  /** nur in der Liste: kommende (auch laufende), undatierte oder vergangene Fahrt */
  period?: 'upcoming' | 'none' | 'past';
  /** nur in der Liste: Die Zeile steht für mehrere regelmäßige Fahrten derselben Rechnung (`date_from` bis `to`) */
  group?: { count: number; to: string } | null;
  /** nur im Einzelabruf */
  warnings?: TripOrderWarning[];
  /** alle Strecken desselben Busses in der Reise; null, wenn es nur diese gibt */
  line?: TripLeg[] | null;
  document_number?: string | null;
}

/** Warum ein Bus oder Fahrer im Zeitraum nicht einfach frei ist (immer ein Hinweis, nie eine Sperre). */
export interface Availability {
  state: 'busy' | 'absent' | 'tight' | 'same_day' | 'away';
  text: string;
}

/** Nicht genannte Busse und Fahrer sind frei. */
export interface AvailabilityResult {
  vehicles: Record<string, Availability>;
  drivers: Record<string, Availability>;
}

export interface BoardConflict {
  field: 'vehicle' | 'driver' | 'driver2';
  state: Availability['state'];
  /** Tag, an dem es zusammentrifft */
  day: string;
}

/** Strecke innerhalb eines Eintrags der Plantafel */
export type BoardLeg = Pick<BoardTrip, 'id' | 'title' | 'date_from' | 'date_to' | 'time' | 'time_to'>;

/**
 * Ein Eintrag der Plantafel: eine Fahrt, oder alle Strecken einer Reise, die derselbe Bus mit denselben Fahrern am Stück fährt. Dann reichen Datum und Uhrzeit
 * vom Beginn der ersten bis zum Ende der letzten Strecke, und `id` ist die erste, die sich noch einteilen lässt.
 */
export interface BoardTrip {
  id: string;
  number: string | null;
  title: string;
  customer: string | null;
  date_from: string | null;
  date_to: string | null;
  labels: TripLabels;
  /** Beginn des Einsatzes als Uhrzeit "HH:MM" */
  time: string | null;
  departure_at: string | null;
  depot_departure_at: string | null;
  depot_return_at: string | null;
  /** Ende des Einsatzes als Uhrzeit "HH:MM" */
  time_to: string | null;
  /** Beginn oder Ende hat noch keine Uhrzeit */
  times_missing: boolean;
  passengers: string | null;
  vehicle_type_label: string | null;
  status: TripOrderStatus;
  status_label: string;
  /** erledigt oder abgerechnet: nicht mehr umzuplanen */
  locked: boolean;
  vehicle_id: string | null;
  vehicle: string | null;
  driver_id: string | null;
  driver: string | null;
  driver2_id: string | null;
  driver2: string | null;
  external_company: string | null;
  /** nur bei mehreren Strecken */
  legs: BoardLeg[];
  line: TripLeg[] | null;
  /** eine der Strecken ist schon ausgegeben */
  needs_reason: boolean;
  warnings: string[];
  /** Terminkonflikte daraus: Bus oder Fahrer ist zur selben Zeit schon verplant oder abwesend */
  conflicts: BoardConflict[];
}

export interface BoardResource {
  id: string;
  name: string;
  detail: string;
  archived: boolean;
}

export interface BoardAbsence {
  driver_id: string;
  label: string;
  start_date: string;
  end_date: string;
}

/** Bus oder Fahrer steht zwischen zwei Strecken einer Reise am Ziel */
export interface BoardAway {
  field: 'vehicle' | 'driver';
  id: string;
  label: string;
  start_date: string;
  end_date: string;
}

export interface Board {
  from: string;
  to: string;
  vehicles: BoardResource[];
  /** null: ohne Berechtigung für Personendaten (Buchhaltung) */
  drivers: BoardResource[] | null;
  absences: BoardAbsence[];
  away: BoardAway[];
  trips: BoardTrip[];
  /** noch einzuteilende Fahrten vor und nach dem Zeitraum, mit dem nächstgelegenen Tag */
  earlier: { count: number; date: string | null };
  later: { count: number; date: string | null };
}

/** Einteilung, die der Benutzer beim Ändern vor sich hatte: So erkennt der Server gleichzeitiges Einteilen. */
export type AssignmentBase = Partial<Pick<TripOrderInput, 'vehicle_id' | 'external_company' | 'driver_id' | 'driver2_id' | 'date_from' | 'date_to' | 'depot_departure_at' | 'depot_return_at'>>;

/** Was das Formular an den Server schickt. Fehlende Felder bleiben unverändert. */
export interface TripOrderInput {
  /** Nur bei Fahrten einer Reise; bei regelmäßigen Fahrten steht die Bezeichnung fest */
  title?: string | null;
  vehicle_id: string | null;
  external_company: string | null;
  external_plate: string | null;
  driver_id: string | null;
  driver2_id: string | null;
  date_from: string | null;
  date_to: string | null;
  /** Geplante Zeiten (UTC). Beginn und Ende in Tagen leitet der Server aus Abfahrt und Rückkehr am Betriebshof ab. */
  depot_departure_at: string | null;
  staging_at: string | null;
  /** Abfahrt beim Kunden */
  departure_at: string | null;
  depot_return_at: string | null;
  passengers: string | null;
  boardings: TripOrderBoarding[];
  driver_note: string | null;
  notes: string | null;
  /** Begründung, nötig bei Änderungen nach dem Ausgeben */
  reason?: string | null;
  scope?: TripScope;
  base?: AssignmentBase;
}

/** Eine Serie regelmäßiger Fahrten: je Datum entsteht ein Fahrtauftrag. */
export interface SeriesInput {
  customer_id: string;
  title: string;
  unit_price: number;
  trip_kind: string;
  dates: string[];
  /** Uhrzeiten "HH:MM"; früher als die Abfahrt am Betriebshof heißt: am nächsten Tag */
  depot_time: string;
  staging_time: string | null;
  time: string | null;
  return_time: string;
  vehicle_id: string | null;
  driver_id: string | null;
}

/** Offene regelmäßige Fahrten eines Kunden in einem Monat ("JJJJ-MM"). */
export interface BillingGroup {
  customer: { id: string; display_name: string; customer_number: string };
  month: string;
  net: string;
  trips: { id: string; date: string; time: string | null; title: string; number: string | null; vehicle: string | null; net: string }[];
}

@Injectable({ providedIn: 'root' })
export class TripOrderService {
  private http = inject(HttpClient);
  private base = '/api/trip-orders';

  list(opts: { q: string; status: string; step?: TripStep | 'laufend' | 'zu_tun' | ''; journeyId: string; page: number }) {
    let params = new HttpParams().set('page', opts.page);
    if (opts.q.trim()) params = params.set('q', opts.q.trim());
    if (opts.status) params = params.set('status', opts.status);
    if (opts.step) params = params.set('step', opts.step);
    if (opts.journeyId) params = params.set('journey_id', opts.journeyId);
    // `trips`: Fahrten hinter den Zeilen, `waiting`: laufende Fahrten, die „Zu tun“ weglässt, `past_page`: Seite, auf der die vergangenen beginnen
    return this.http.get<Page<TripOrder> & { trips?: number; waiting?: number; past_page?: number | null }>(this.base, { params });
  }

  get(id: string) {
    return this.http.get<TripOrder>(`${this.base}/${id}`);
  }

  update(id: string, data: Partial<TripOrderInput>) {
    return this.http.put<TripOrder>(`${this.base}/${id}`, data);
  }

  /** Bleibt der Bus nach dieser Strecke am Ziel, oder fährt er bis zur nächsten nach Hause? */
  setStay(id: string, stays: boolean) {
    return this.http.put<TripOrder>(`${this.base}/${id}/stay`, { stays });
  }

  /** Plantafel ab einem Tag ("JJJJ-MM-TT") */
  board(from: string, days: number) {
    return this.http.get<Board>(`${this.base}/board`, { params: { from, days } });
  }

  /** Wer ist im Zeitraum belegt oder abwesend? `except`: die Fahrt selbst zählt nicht. `scope`: Bei mehreren Strecken zählt der ganze Zeitraum. */
  availability(o: { from: string; to: string | null; departureAt: string | null; depotDepartureAt: string | null; depotReturnAt: string | null; except: string; scope?: TripScope }) {
    let params = new HttpParams().set('from', o.from).set('except', o.except);
    if (o.scope && o.scope !== 'leg') params = params.set('scope', o.scope);
    if (o.to) params = params.set('to', o.to);
    if (o.departureAt) params = params.set('departure_at', o.departureAt);
    if (o.depotDepartureAt) params = params.set('depot_departure_at', o.depotDepartureAt);
    if (o.depotReturnAt) params = params.set('depot_return_at', o.depotReturnAt);
    return this.http.get<AvailabilityResult>(`${this.base}/availability`, { params });
  }

  /** Ausgabe zurücknehmen: wieder frei änderbar, die Nummer bleibt. */
  revoke(id: string, reason: string) {
    return this.http.post<TripOrder>(`${this.base}/${id}/revoke`, { reason });
  }

  issue(id: string) {
    return this.http.post<TripOrder>(`${this.base}/${id}/issue`, {});
  }

  createSeries(data: SeriesInput) {
    return this.http.post<{ created: number; skipped: number }>(`${this.base}/series`, data);
  }

  /** Regelmäßige Fahrt streichen (`dropped`) oder wieder aufnehmen */
  drop(id: string, dropped: boolean) {
    return this.http.post(`${this.base}/${id}/drop`, { dropped });
  }

  billingGroups() {
    return this.http.get<BillingGroup[]>(`${this.base}/billing`);
  }

  createMonthInvoice(ids: string[]) {
    return this.http.post<{ id: string }>(`${this.base}/billing`, { ids });
  }

  /** Fahrer-PDF (ohne Preise) für die Druckvorschau */
  pdf(id: string) {
    return this.http.get(`${this.base}/${id}/pdf`, { responseType: 'blob' });
  }
}

/** Die Schritte in der Reihenfolge, in der sie dringend sind. Texte für Startseite und Filter. */
export const TRIP_STEPS: { value: TripStep; label: string; planning: boolean; waiting?: boolean }[] = [
  { value: 'umplanen', label: 'Umplanen: doppelt verplant oder abwesend', planning: true },
  { value: 'einteilen', label: 'Einteilen: Bus, Fahrer oder Datum fehlt', planning: true },
  { value: 'ausgeben', label: 'An Fahrer ausgeben', planning: true },
  { value: 'erfassen', label: 'Rückerfassen: Fahrt ist vorbei', planning: false },
  { value: 'abrechnen', label: 'Abrechnen: regelmäßige Fahrt ist vorbei', planning: false },
  { value: 'berechnen', label: 'Rechnung erstellen oder festschreiben', planning: false },
  { value: 'abwarten', label: 'Beim Fahrer: Fahrt steht bevor', planning: false, waiting: true },
  { value: 'zahlung', label: 'Rechnung noch nicht bezahlt', planning: false, waiting: true },
];

/** Wohin der nächste Schritt führt */
export function tripStepLink(o: TripOrder): string[] {
  if (o.next_step?.step === 'abrechnen') return ['/fahrtauftraege/monatsrechnung'];
  if (o.next_step?.document_id) return ['/belege', o.next_step.document_id];
  return o.next_step?.step === 'erfassen' ? ['/fahrtauftraege', o.id, 'rueckerfassung'] : ['/fahrtauftraege', o.id];
}

/** Filter der Liste: die Stände und zusätzlich „Abgesagt“. */
export const TRIP_ORDER_STATUS: { value: TripOrderStatus | 'abgesagt' | 'zu_erfassen'; label: string }[] = [
  { value: 'zu_erfassen', label: 'Noch zu erfassen' },
  { value: 'entwurf', label: 'Zu disponieren' },
  { value: 'disponiert', label: 'Disponiert' },
  { value: 'ausgegeben', label: 'Ausgegeben' },
  { value: 'erledigt', label: 'Rückerfasst' },
  { value: 'abgesagt', label: 'Abgesagt' },
];

/** Farbe des Stand-Abzeichens: abgesagt = rot, offen = gelb, disponiert = blau, ausgegeben = grün, erledigt = grau */
export function statusBadge(order: { status: TripOrderStatus; cancelled_at?: string | null }): string {
  if (order.cancelled_at) return 'text-bg-danger';
  return { entwurf: 'text-bg-warning', disponiert: 'text-bg-info', ausgegeben: 'text-bg-success', erledigt: 'text-bg-secondary' }[order.status];
}
