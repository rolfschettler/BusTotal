import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { SentMail } from './mail.service';
import { busy } from './busy.service';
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

export type TripStep = 'umplanen' | 'einteilen' | 'ausgeben' | 'informieren' | 'erfassen' | 'abrechnen' | 'berechnen' | 'abwarten' | 'zahlung';

/** Was an einem Fahrtauftrag als Nächstes zu tun ist (Regel im Server: TripAttention) */
export interface TripNextStep {
  /** Nur beim Warten auf eine Fahrt der Reise: erster Tag, an dem die Rückerfassung geht, und ob er schon da ist */
  report_from?: string;
  report_open?: boolean;
  step: TripStep;
  /** Taste; null: gerade nichts zu tun, die Fahrt wird aber weiter verfolgt */
  label: string | null;
  /** warum, z. B. „Bus und Fahrer fehlen“ */
  text: string;
  /** dringend: beginnt in den nächsten 7 Tagen, ist schon vorbei oder die Zahlung ist überfällig */
  soon: boolean;
  /** Rechnung, um die es geht; gibt es noch keine, der Auftrag dazu */
  document_id?: string | null;
  /** Noch keine Rechnung: der Auftrag, aus dem sie entsteht */
  create_from?: string | null;
  /** Dieser Bus ist fertig, ein anderer derselben Reise noch nicht: dorthin führt die Taste (`report`: gleich zur Rückerfassung) */
  trip?: { id: string; report: boolean };
}

/** Bezeichnungen für Beginn und Ende einer Strecke: Am Ziel der Reise startet der Bus nicht vom Betriebshof. */
export interface TripLabels {
  /** „Abfahrt Betriebshof“, „Abfahrt am Ziel“ oder „Abfahrt“ */
  start: string;
  /** „Rückkehr Betriebshof“, „Ankunft am Ziel“ oder „Ende der Fahrt“ */
  end: string;
  /** Erster und letzter Halt; leer am Betriebshof und ohne geplante Route */
  start_place: string;
  end_place: string;
}

/** Eine Strecke im Fahrtauftrag. In der Liste kommen nur `id`, `title` und `date_from`. Zeitpunkte sind UTC (ISO). */
export interface TripLeg {
  id: string;
  title: string;
  /** Bereitstellungsort: von Hand eingetragen, sonst der erste Halt der geplanten Strecke */
  pickup_place: string | null;
  /** Wohin: von Hand eingetragen, sonst der letzte Halt der geplanten Strecke; leer: noch nicht bekannt */
  destination: string | null;
  /** Rückfahrt der Gäste im selben Einsatz: Ausstieg, leer wenn wie Bereitstellungsort */
  return_place: string | null;
  has_return: boolean;
  /** Fahrt mit Festpreis: Bereitstellungsort, Ziel und Reisetage sind mit dem Auftrag vereinbart */
  agreed?: boolean;
  /** Geht der Einsatz nach der Ankunft am Ziel weiter? Sonst ist die Ankunft sein Ende. */
  has_arrival: boolean;
  /** Fährt der Bus nach dem Ausstieg der Gäste noch zum Betriebshof? */
  has_return_arrival: boolean;
  date_from: string | null;
  date_to: string | null;
  /** Beginnt und endet sie am Betriebshof? Sonst steht der Bus am Ziel der Reise. */
  from_depot: boolean;
  to_depot: boolean;
  starts_at: string | null;
  staging_at: string | null;
  /** Abfahrt beim Kunden */
  departure_at: string | null;
  /** Ankunft am Ziel, meist nur geschätzt */
  arrival_at: string | null;
  /** Abfahrt am Ziel zur Rückfahrt der Gäste */
  return_at: string | null;
  /** Ankunft der Gäste nach der Rückfahrt, meist nur geschätzt */
  return_arrival_at: string | null;
  ends_at: string | null;
  labels: TripLabels;
  /** Je Feld die Zeit, die sich aus der geplanten Strecke ergibt (nur im Einzelabruf) */
  route_times?: Record<string, { at: string; state: 'passt' | 'zu_knapp' }>;
  boardings: TripOrderBoarding[];
}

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
  /** Alle Strecken dieses Busses, in Fahrtreihenfolge */
  /** Ziel der ersten Strecke; leer: noch nicht bekannt */
  destination?: string;
  /** Wohin die Gäste nach der letzten Strecke zurückfahren, wenn das keine Strecke sagt */
  homeward?: string;
  legs: TripLeg[];
  /** Beginn der ersten und Ende der letzten Strecke (UTC) */
  starts_at: string | null;
  ends_at: string | null;
  /** Personenzahl als Text: „20“ ebenso wie „ca. 20 Pers.“ */
  passengers: string | null;
  vehicle: { id: string; display_name: string; seats: number | null } | null;
  vehicle_id: string | null;
  external_company: string | null;
  external_plate: string | null;
  driver: { id: string; display_name: string } | null;
  driver_id: string | null;
  driver2: { id: string; display_name: string } | null;
  driver2_id: string | null;
  /** nur im Einzelabruf: von Hand eingetragen, sonst aus Streckenplanung, Standard-Betriebshof und Kundenstamm */
  depot_place?: string | null;
  contact_name?: string | null;
  contact_phone?: string | null;
  driver_note: string | null;
  notes: string | null;
  collective_only: boolean;
  /** Netto je Fahrt, nur bei regelmäßigen Fahrten ohne Reise */
  unit_price?: string | null;
  billing_status: string;
  billing_document?: { id: string; number: string | null } | null;
  /** gesetzt, wenn die Reise abgesagt oder die regelmäßige Fahrt gestrichen wurde; der Stand darunter bleibt für die Rücknahme erhalten */
  cancelled_at?: string | null;
  /** Der Auftrag wurde mit „Stornieren und neu“ storniert: Nummer und Grund; null: gilt oder die Reise ist abgesagt */
  voided?: { number: string; reason: string } | null;
  /** null: Rechnung bezahlt oder Fahrt abgesagt */
  next_step?: TripNextStep | null;
  /** nur in der Liste: kommende (auch laufende), undatierte oder vergangene Fahrt */
  period?: 'upcoming' | 'none' | 'past';
  /** nur in der Liste: Die Zeile steht für mehrere regelmäßige Fahrten derselben Rechnung (`date_from` bis `to`) */
  group?: { count: number; to: string } | null;
  /** nur im Einzelabruf */
  warnings?: TripOrderWarning[];
  /** „Noch einzutragen: Ziel, Uhrzeiten (Abfahrt Betriebshof, Rückkehr Betriebshof). Noch zu disponieren: Bus, Fahrer.“, leer sobald alles geplant ist */
  missing_text?: string;
  /** Die Rückerfassung lässt sich ausfüllen (ab dem ersten Fahrttag) */
  report_open?: boolean;
  /** Der Auftrag hat sich geändert, seit der Fahrer ihn hat */
  changed_at?: string | null;
  /** weitere Aufträge desselben Busses in dieser Reise */
  stay?: Stay | null;
  siblings?: { id: string; number: string | null; title: string; date_from: string | null; status_label: string; issued: boolean }[];
  /** Ausflug mit dem Bus einer Hin- und Rückfahrt: der Auftrag, in dem erfasst und abgerechnet wird */
  main_order?: { id: string; number: string | null; title: string } | null;
  document_number?: string | null;
  /** nur im Einzelabruf: Versandverlauf, neueste Mail zuerst */
  mails?: SentMail[];
  /** nur im Einzelabruf: Rechnung zur Fahrt (ohne Nummer: Entwurf) oder der Auftrag, aus dem sie jetzt entstehen kann */
  invoice?: { id: string; number: string | null } | null;
  invoice_from?: string | null;
  /** Eine Rechnung gilt für alle Busse der Reise: so viele sind es */
  invoice_buses?: number;
}

/** Warum ein Bus oder Fahrer im Zeitraum nicht einfach frei ist (immer ein Hinweis, nie eine Sperre). */
export interface Availability {
  state: 'busy' | 'absent' | 'blocked' | 'tight' | 'same_day' | 'deadline';
  text: string;
  /** Abgelaufene Frist (HU, Fahrerkarte …); bei `state` „deadline“ sonst frei */
  deadline?: string;
}

/** Nicht genannte Busse und Fahrer sind frei. */
export interface AvailabilityResult {
  vehicles: Record<string, Availability>;
  drivers: Record<string, Availability>;
}

export interface BoardConflict {
  field: 'vehicle' | 'driver' | 'driver2';
  state: Exclude<Availability['state'], 'deadline'>;
  /** Tag, an dem es zusammentrifft */
  day: string;
}

/** Strecke innerhalb eines Fahrtauftrags auf der Plantafel */
export interface BoardLeg extends Pick<TripLeg, 'id' | 'title' | 'date_from' | 'date_to' | 'labels'> {
  /** Beginn und Ende als Uhrzeit "HH:MM" */
  time: string | null;
  time_to: string | null;
}

/** Der Bus bleibt am Ziel: Bus und Fahrer gelten für alle diese Fahrten. `issued`: Titel der Aufträge, die der Fahrer schon hat */
export interface Stay {
  count: number;
  issued: string[];
}

/** Ein Fahrtauftrag auf der Plantafel, vom Beginn der ersten bis zum Ende der letzten Strecke */
export interface BoardTrip {
  stay?: Stay | null;
  /** Der Bus wartet danach am Ziel, bis zu diesem Beginn der nächsten Fahrt. Bus und Fahrer sind so lange belegt. */
  waits?: { date: string; time: string | null } | null;
  id: string;
  number: string | null;
  title: string;
  customer: string | null;
  date_from: string | null;
  date_to: string | null;
  /** Beginn des Einsatzes als Uhrzeit "HH:MM" */
  time: string | null;
  starts_at: string | null;
  ends_at: string | null;
  /** Ende des Einsatzes als Uhrzeit "HH:MM" */
  time_to: string | null;
  /** Ziel der ersten Strecke */
  destination?: string;
  /** Mindestens einer Strecke fehlt das Ziel */
  destination_missing?: boolean;
  /** Mindestens einer Strecke fehlen Uhrzeiten */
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
  legs: BoardLeg[];
  warnings: string[];
  /** Terminkonflikte daraus: Bus oder Fahrer ist zur selben Zeit schon verplant, abwesend oder gesperrt */
  conflicts: BoardConflict[];
}

export interface BoardResource {
  id: string;
  name: string;
  detail: string;
  archived: boolean;
}

/** Zeitraum, in dem ein Fahrer abwesend oder ein Bus gesperrt ist */
export interface BoardAway {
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
  absences: (BoardAway & { driver_id: string })[];
  /** Bus gesperrt, zum Beispiel für die Werkstatt */
  blocks: (BoardAway & { vehicle_id: string })[];
  trips: BoardTrip[];
  /** noch einzuteilende Fahrten vor und nach dem Zeitraum, mit dem nächstgelegenen Tag */
  earlier: { count: number; date: string | null };
  later: { count: number; date: string | null };
}

/** Einteilung, die der Benutzer beim Ändern vor sich hatte: So erkennt der Server gleichzeitiges Einteilen. */
export type AssignmentBase = Partial<Pick<TripOrder, 'vehicle_id' | 'external_company' | 'driver_id' | 'driver2_id' | 'date_from' | 'date_to' | 'starts_at' | 'ends_at'>>;

/** Was das Formular an den Server schickt. Fehlende Felder bleiben unverändert. */
export interface TripOrderInput {
  /** Nur bei Fahrten einer Reise; bei regelmäßigen Fahrten steht die Bezeichnung fest */
  title?: string | null;
  vehicle_id: string | null;
  external_company: string | null;
  external_plate: string | null;
  driver_id: string | null;
  driver2_id: string | null;
  /** Zeiten (UTC) und Zustiege je Strecke; die Tage leitet der Server daraus ab */
  legs: ({ id: string } & Partial<Pick<TripLeg, 'pickup_place' | 'destination' | 'date_from' | 'date_to' | 'starts_at' | 'staging_at' | 'departure_at' | 'arrival_at' | 'return_place' | 'return_at' | 'return_arrival_at' | 'ends_at' | 'boardings'>>)[];
  passengers: string | null;
  depot_place: string | null;
  contact_name: string | null;
  contact_phone: string | null;
  driver_note: string | null;
  notes: string | null;
  base?: AssignmentBase;
}

/** „Neue Fahrt“: eine einzelne Fahrt. `confirmed`: Der Kunde hat zugesagt, sonst entsteht ein Angebot. */
export type TripPricing = 'fest' | 'strecke';

export interface NewTripInput {
  /** Festpreis oder nach Strecke: steht von Anfang an fest. Nach Strecke gibt es hier weder Preis noch Zusage. */
  pricing: TripPricing;
  customer_id: string;
  pickup_place: string;
  destination: string;
  date_from: string;
  date_to: string;
  /** Der Bus bringt die Gäste nur hin */
  one_way: boolean;
  /** Fahrt ins Ausland: Die Rückerfassung ist dann Pflicht */
  abroad: boolean;
  vehicle_type: string;
  buses: number;
  /** Netto für alle Busse; nur beim Angebot darf er fehlen */
  price?: number | null;
  trip_kind?: string;
  confirmed?: boolean;
}

/** Was daraus entstanden ist. Beim Angebot sind Nummer und Fahrtaufträge leer. */
export interface CreatedTrip {
  /** null: Fahrt nach Strecke, der Beleg entsteht erst aus der geplanten Strecke */
  document_id: string | null;
  /** nur nach Strecke: die Fahrt, deren Strecken noch zu planen sind */
  journey_id?: string;
  number: string | null;
  trip_order_ids: string[];
}

/** Eine Serie regelmäßiger Fahrten: je Datum entsteht ein Fahrtauftrag. */
export interface SeriesInput {
  customer_id: string;
  title: string;
  pickup_place: string | null;
  destination: string;
  unit_price: number;
  trip_kind: string;
  dates: string[];
  /** Uhrzeiten "HH:MM"; früher als die Abfahrt am Betriebshof heißt: am nächsten Tag */
  depot_time: string;
  staging_time: string | null;
  arrival_time: string | null;
  /** Abfahrt am Ziel zur Rückfahrt der Gäste und wo sie aussteigen (null: am Bereitstellungsort) */
  back_time: string | null;
  /** Ankunft nach der Rückfahrt, geschätzt */
  back_arrival_time: string | null;
  return_place: string | null;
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
  /**
   * `date`: Abfahrt beim Kunden; `shift`: Tag der Abfahrt am Betriebshof, wenn er ein anderer ist (Nachtschicht).
   * `extras`: was unterwegs dazukam und mit in die Rechnung kommt (`net` null: Betrag fehlt noch)
   */
  trips: { id: string; date: string; shift: string | null; time: string | null; title: string; number: string | null; vehicle: string | null; net: string; extras: { title: string; net: string | null }[] }[];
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

  /** Plantafel ab einem Tag ("JJJJ-MM-TT") */
  board(from: string, days: number) {
    return this.http.get<Board>(`${this.base}/board`, { params: { from, days } });
  }

  /** Wer ist im Zeitraum belegt, abwesend oder gesperrt? `except`: die Fahrt selbst zählt nicht. */
  availability(o: { from: string; to: string | null; startsAt: string | null; endsAt: string | null; except: string }) {
    let params = new HttpParams().set('from', o.from).set('except', o.except);
    if (o.to) params = params.set('to', o.to);
    if (o.startsAt) params = params.set('starts_at', o.startsAt);
    if (o.endsAt) params = params.set('ends_at', o.endsAt);
    return this.http.get<AvailabilityResult>(`${this.base}/availability`, { params });
  }

  /** Ausgabe zurücknehmen: wieder frei änderbar, die Nummer bleibt. */
  revoke(id: string) {
    return this.http.post<TripOrder>(`${this.base}/${id}/revoke`, {});
  }

  issue(id: string) {
    return this.http.post<TripOrder>(`${this.base}/${id}/issue`, {});
  }

  createTrip(data: NewTripInput) {
    return this.http.post<CreatedTrip>('/api/new-trip', data, busy('Fahrt wird angelegt …'));
  }

  createSeries(data: SeriesInput) {
    return this.http.post<{ created: number; skipped: number }>(`${this.base}/series`, data, busy('Fahrten werden angelegt …'));
  }

  /** Regelmäßige Fahrt streichen (`dropped`) oder wieder aufnehmen */
  drop(id: string, dropped: boolean) {
    return this.http.post(`${this.base}/${id}/drop`, { dropped });
  }

  billingGroups() {
    return this.http.get<BillingGroup[]>(`${this.base}/billing`);
  }

  createMonthInvoice(ids: string[]) {
    return this.http.post<{ id: string }>(`${this.base}/billing`, { ids }, busy('Monatsrechnung wird erstellt …'));
  }

  /** Fahrer-PDF (ohne Preise) für die Druckvorschau */
  pdf(id: string) {
    return this.http.get(`${this.base}/${id}/pdf`, { responseType: 'blob' });
  }
}

/** Die Schritte in der Reihenfolge, in der sie dringend sind. Texte für Startseite und Filter. */
export const TRIP_STEPS: { value: TripStep; label: string; planning: boolean; waiting?: boolean }[] = [
  { value: 'umplanen', label: 'Umplanen: doppelt verplant, abwesend oder gesperrt', planning: true },
  { value: 'einteilen', label: 'Disponieren: Ziel, Termine, Bus oder Fahrer offen', planning: true },
  { value: 'ausgeben', label: 'An Fahrer ausgeben', planning: true },
  { value: 'informieren', label: 'Geändert: Fahrer neu informieren', planning: true },
  { value: 'erfassen', label: 'Rückerfassen: Fahrt ist vorbei', planning: false },
  { value: 'abrechnen', label: 'Abrechnen: regelmäßige Fahrt ist vorbei', planning: false },
  { value: 'berechnen', label: 'Rechnung erstellen, festschreiben oder verschicken', planning: false },
  { value: 'abwarten', label: 'Beim Fahrer: Fahrt steht bevor', planning: false, waiting: true },
  { value: 'zahlung', label: 'Rechnung noch nicht bezahlt', planning: false, waiting: true },
];

/** Wohin der nächste Schritt führt */
export function tripStepLink(o: Pick<TripOrder, 'id' | 'next_step'>): string[] {
  if (o.next_step?.step === 'abrechnen') return ['/fahrtauftraege/monatsrechnung'];
  const other = o.next_step?.trip;
  if (other) return ['/fahrtauftraege', other.id, ...(other.report ? ['rueckerfassung'] : [])];
  if (o.next_step?.document_id) return ['/belege', o.next_step.document_id];
  return o.next_step?.step === 'erfassen' ? ['/fahrtauftraege', o.id, 'rueckerfassung'] : ['/fahrtauftraege', o.id];
}

/** Zu „Abrechnen“: Kunde und Monat dieser Fahrt, damit die Monatsrechnung gleich darauf steht */
export function billingQuery(step: string | undefined, customerId: string | null | undefined, date: string | null): { kunde: string; monat: string } | undefined {
  return step === 'abrechnen' && customerId && date ? { kunde: customerId, monat: date.slice(0, 7) } : undefined;
}

export function tripStepQuery(o: Pick<TripOrder, 'next_step' | 'customer' | 'date_from'>) {
  return billingQuery(o.next_step?.step, o.customer?.id, o.date_from);
}

/** Filter der Liste: die Stände und zusätzlich „Abgesagt“. */
export const TRIP_ORDER_STATUS: { value: TripOrderStatus | 'abgesagt' | 'zu_erfassen'; label: string }[] = [
  { value: 'zu_erfassen', label: 'Noch zu erfassen' },
  { value: 'entwurf', label: 'Zu planen' },
  { value: 'disponiert', label: 'Geplant' },
  { value: 'ausgegeben', label: 'Ausgegeben' },
  { value: 'erledigt', label: 'Rückerfasst' },
  { value: 'abgesagt', label: 'Abgesagt' },
];

/** Farbe des Stand-Abzeichens: abgesagt = rot, offen = gelb, geplant = blau, ausgegeben = grün, erledigt = grau */
export function statusBadge(order: { status: TripOrderStatus; cancelled_at?: string | null }): string {
  if (order.cancelled_at) return 'text-bg-danger';
  return { entwurf: 'text-bg-warning', disponiert: 'text-bg-info', ausgegeben: 'text-bg-success', erledigt: 'text-bg-secondary' }[order.status];
}
