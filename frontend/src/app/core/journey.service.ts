import { Process } from './process.service';
import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { busy } from './busy.service';
import { Page } from './customer.service';
import { DocumentTypeValue, JourneyDocument, JourneyTripOrders, OwnFigures, SectionKindValue, TripKindValue } from './document.service';
import { TourPayload } from './pricing.service';
import { RouteResult } from './route.service';
import { TripNextStep, TripOrderStatus } from './trip-order.service';

/** Der Kunde einer Reise in der Kurzform der Oberfläche */
export interface JourneyCustomer {
  id: string;
  customer_number: string;
  display_name: string;
  company_name?: string | null;
  first_name?: string | null;
  last_name?: string | null;
  postal_code?: string | null;
  city?: string | null;
}

/** Stand der Reise: abgesagt von Hand, abgeschlossen von selbst (vorbei und Rechnung bezahlt, oder der Kunde hat abgelehnt), sonst laufend. */
export type JourneyState = 'laufend' | 'abgeschlossen' | 'abgesagt';

/** Ansicht der Reisenliste (gefiltert wird auf dem Server). */
export type JourneyView = 'laufende' | 'abgeschlossen' | 'abgesagt' | 'alle';

export const JOURNEY_VIEWS: { value: JourneyView; label: string }[] = [
  { value: 'laufende', label: 'Laufende' },
  { value: 'abgeschlossen', label: 'Abgeschlossen' },
  { value: 'abgesagt', label: 'Abgesagt' },
  { value: 'alle', label: 'Alle' },
];

/** Eine Seite der Reisenliste; other_matches: Treffer der Suche außerhalb der gewählten Ansicht. */
export type JourneyPage = Page<JourneyRow> & { other_matches: number };

/** Was eine Absage bewirkt. */
export interface CancellationPreview {
  orders: { id: string; number: string | null; title: string; bus_no: number; status_label: string; drivers: string[] }[];
  /** erledigte Fahrtaufträge, die unverändert bleiben */
  kept: number;
  payments: { id: string; number: string; type_label: string; paid: string }[];
  paid_total: string;
}

/** Zeile der Reisenliste. Stand und Betrag sind aus den Belegen abgeleitet, nicht gespeichert. */
export interface JourneyRow {
  id: string;
  title: string;
  date_from: string | null;
  date_to: string | null;
  customer: JourneyCustomer | null;
  state: JourneyState;
  sections_count: number;
  document_count: number;
  /** weitestgehender festgeschriebener Beleg: Rechnung vor Auftragsbestätigung vor Angebot (nicht storniert), sonst der Entwurf; null ohne einen solchen */
  stage: DocumentTypeValue | null;
  /** nur ein Entwurf, noch nichts festgeschrieben */
  stage_draft?: boolean;
  stage_document_id: string | null;
  /** Brutto dieses Belegs */
  amount: string | null;
  /** Dieselbe Zeile wie in der Vorgangsliste: Grundlage für „Nächster Schritt“ */
  process: Process;
  created_at: string;
}

/** Zustand einer Strecke gegenüber dem geltenden Beleg: neu (noch keine Positionen), geändert (Eingaben anders als bei der Berechnung), aktuell, von_hand (Preis von Hand, hängt nicht an der Strecke), ohne_preis (weder Positionen noch Kilometer: erst planen). */
export type SectionState = 'neu' | 'geaendert' | 'aktuell' | 'von_hand' | 'ohne_preis';

/** Etwas, das zwischen Beleg, Strecke und Fahrtauftrag nicht zusammenpasst (RouteComparison auf dem Server). */
export interface RouteCheck {
  kind: 'nicht_geplant' | 'rueckfahrt_fehlt' | 'zu_knapp';
  section_id: string;
  order_id: string | null;
  label: string;
  entered: string;
  planned: string;
}

/** Strecken gegenüber dem geltenden Beleg (Entwurf, sonst Auftragsbestätigung, sonst Angebot) und was die Taste tut. */
export interface QuoteStatus {
  draft_id: string | null;
  draft_type: DocumentTypeValue | null;
  issued_id: string | null;
  issued_type: DocumentTypeValue | null;
  sections: { id: string; state: SectionState }[];
  /** erstellen, Entwurf aktualisieren, neues Angebot, Auftrag stornieren und neu; null: nichts davon ist möglich oder nötig */
  action: 'create' | 'sync' | 'new_offer' | 'restart' | null;
  /** Zahl der neuen, geänderten und entfernten Strecken */
  pending: number;
  /** Warum sich die Strecken nicht mehr ändern lassen, mit dem Weg zur Lösung (Zusage, Rechnung, Rückerfassung, Absage); null: Sie lassen sich ändern */
  locked: string | null;
}

/** Eine Strecke auf der Reise-Seite. */
export interface JourneyDetailSection {
  id: string;
  kind: SectionKindValue;
  kind_label: string;
  title: string;
  /** Fahrtdatum (freiwillig) und Zuschlag in Prozent: bestimmen die Preise an Wochenende und Feiertag */
  start_on: string | null;
  surcharge_percent: number;
  /** Eigene Angaben einer Strecke ohne Tour (etwa einer Fahrt vor Ort), sonst null */
  own?: OwnFigures | null;
  /** Einzelne Fahrt nach Strecke: Jeder Bus hat seine eigene */
  by_route?: boolean;
  bus_no?: number | null;
  drivers?: number;
  /** Fahrt einer Reise. Nach Strecke hat jeder Bus eine eigene Zeile mit derselben `id`. `included`: Ausflug, der mit der Hin- und Rückfahrt abgerechnet wird */
  ride?: { id: string; way: RideWay; pricing: 'fest' | 'strecke'; price: number | null; abroad: boolean; bus_numbers: number[]; included: boolean; ends_on: string | null } | null;
  /** Von und Nach einer Strecke ohne Route; mit Route stehen sie in `trip` */
  pickup_place?: string | null;
  destination?: string | null;
  vehicles: { type: string | null; label: string | null; count: number }[];
  trip: { id: string | null; title: string; loaded_km: number; empty_km: number; drive_s: number; days: number; from: string | null; to: string | null; round_trip: boolean } | null;
}

/** Hin und zurück, nur eine Richtung, oder ein Ausflug am Reiseziel */
export type RideWay = 'hin_rueck' | 'hin' | 'rueck' | 'vor_ort';

/** Eine Fahrt der Reise, wie das Formular sie schickt */
export interface RideBody {
  way: RideWay;
  pickup_place: string;
  destination: string;
  date_from: string;
  date_to: string;
  abroad: boolean;
  /** Busse, die in der Reise schon vorkommen, und wie viele dazukommen */
  bus_numbers: number[];
  new_buses: number;
  vehicle_type: string | null;
  /** null: Ausflug, der mit der Hin- und Rückfahrt abgerechnet wird */
  pricing: 'fest' | 'strecke' | null;
  price: number | null;
}

/** Ein Bus der Reise. `home`: seine Hin- und Rückfahrt, mit der ein Ausflug abgerechnet wird */
export interface JourneyBus {
  no: number;
  type: string | null;
  type_label: string | null;
  /** Wann der Bus am Reiseziel steht. `home`: während seiner Hin- und Rückfahrt, ein Ausflug wird dann mit ihr abgerechnet */
  stays: { id: string; title: string; pricing: 'fest' | 'strecke'; home: boolean; date_from: string; date_to: string | null }[];
}

/** Ein Fahrtauftrag in der Tabelle auf der Reise-Seite. */
export interface JourneyTripOrderRow {
  id: string;
  number: string | null;
  title: string;
  bus_no: number;
  vehicle_type_label: string | null;
  status: TripOrderStatus;
  status_label: string;
  cancelled_at: string | null;
  date_from: string | null;
  date_to: string | null;
  vehicle: string | null;
  external_company: string | null;
  drivers: string[];
  /** Titel der Strecken, die dieser Bus fährt */
  legs: string[];
  /** Der Auftrag hat sich geändert, seit der Fahrer ihn hat */
  changed_at: string | null;
  next_step: TripNextStep | null;
}

export interface JourneyDetail {
  id: string;
  title: string;
  date_from: string | null;
  date_to: string | null;
  customer: JourneyCustomer | null;
  /** Reise aus einzelnen Fahrten (auch noch leer); sonst eine einzelne Fahrt */
  collection?: boolean;
  buses?: JourneyBus[];
  sections: JourneyDetailSection[];
  documents: (JourneyDocument & { document_date: string | null; subject: string | null })[];
  stage: DocumentTypeValue | null;
  /** nur ein Entwurf, noch nichts festgeschrieben */
  stage_draft?: boolean;
  stage_document_id: string | null;
  amount: string | null;
  document_count: number;
  trip_orders: JourneyTripOrders;
  trip_order_list: JourneyTripOrderRow[];
  route_check: RouteCheck[];
  quote: QuoteStatus;
  state: JourneyState;
  cancelled_on: string | null;
  cancel_reason: string | null;
}

/**
 * Eine Strecke für die Reise: Art, Quelle (Tour aus dem Archiv ODER in der Streckenplanung berechnete Tour ODER eigene Angaben mit
 * Bezeichnung, Kilometern, Fahrzeit in Minuten und Tagen), Fahrzeugbedarf, freiwillig Fahrtdatum und Zuschlag.
 */
export interface SectionBody {
  kind: SectionKindValue;
  trip_id?: string;
  tour?: TourPayload;
  own?: { title: string; loaded_km: number; drive_minutes: number; days: number };
  start_on?: string | null;
  surcharge_percent?: number;
  vehicles: { type: string; count: number }[];
  /** Von und Nach, nur ohne Route */
  pickup_place?: string | null;
  destination?: string | null;
  /** von Hand geänderte Werte einer berechneten Route */
  figures?: SectionFigures;
}

/** Die Werte einer Strecke, aus denen der Preis entsteht. */
export interface SectionFigures {
  loaded_km: number;
  empty_km: number;
  drive_s: number;
  days: number;
}

/** Ein Ort im gespeicherten Plan einer Strecke. */
export interface PlanPlace {
  label: string;
  lat: number;
  lon: number;
}

/** Eine Strecke zum Bearbeiten in der Streckenplanung. */
export interface SectionEditData {
  journey: { id: string; title: string };
  id: string;
  kind: SectionKindValue;
  kind_label: string;
  title: string;
  /** Von und Nach einer Strecke ohne Route */
  pickup_place?: string | null;
  destination?: string | null;
  start_on: string | null;
  surcharge_percent: number;
  vehicles: { type: string | null; count: number }[];
  /** die gültigen Werte (auch von Hand geänderte) */
  figures: SectionFigures;
  /** Kopie der Route (Halte als Text, Teilstrecken); null: Strecke ohne Route */
  tour: (Omit<TourPayload, 'plan'> & { trip_kind: TripKindValue | null }) | null;
  /** Orte mit Lage, Betriebshof und Ergebnis zum Wiederöffnen; null bei älteren Strecken und ohne Route */
  plan: {
    depot_id: string | null;
    depot_other: PlanPlace | null;
    from_depot?: boolean;
    return_to_depot: boolean;
    start_at: string | null;
    stops: (PlanPlace & { dwell_minutes: number; driver_free: boolean })[];
    route: Omit<RouteResult, 'geometry'> | null;
    geometry: [number, number][] | null;
    calculated: SectionFigures;
  } | null;
  /** Nummer des festgeschriebenen Belegs, in dem die Strecke steht (er behält seinen Stand) */
  frozen_by: string | null;
  /** Bewusst ohne Rückfahrt geplant */
  one_way?: boolean;
  /** Fahrt nach Strecke: welcher Bus, ob es ins Ausland geht, wie viele Fahrer. `included`: Ausflug, der mit der Hin- und Rückfahrt abgerechnet wird */
  by_route?: { bus_no: number; abroad: boolean; drivers?: number; included?: boolean } | null;
  /** Warum sich die Strecke nicht mehr ändern lässt; null: Sie lässt sich ändern */
  locked?: string | null;
  /** Was Beleg und Fahrtauftrag schon wissen; null ohne Beleg */
  order?: PlanningHints | null;
}

/** Angaben aus Beleg und Fahrtauftrag für die Streckenplanung (RouteComparison::planningHints). */
export interface PlanningHints {
  number: string | null;
  /** null: Es gibt noch keinen Beleg, die Tage stammen aus „Neue Fahrt“ */
  type: DocumentTypeValue | null;
  date_from: string | null;
  date_to: string | null;
  /** Preis von Hand: Die Strecke ändert weder Preis noch Reisetage */
  by_hand: boolean;
  /** Den Reisetag legt der festgeschriebene Beleg fest */
  date_fixed: boolean;
  /** Fahrtauftrag rückerfasst oder abgerechnet: Er ändert sich nicht mehr */
  locked: boolean;
  return_expected: boolean;
  /** Abfahrt am Betriebshof und beim Kunden, „06:00“ */
  depot_time: string | null;
  customer_time: string | null;
  /** Abfahrt beim Kunden (nach der Anfahrt vom Betriebshof) und Abfahrt zur Rückfahrt laut Fahrtauftrag */
  departure_at?: string | null;
  return_at?: string | null;
}

/** Änderung einer Strecke; `tour` nur mit neuer Route. */
export interface SectionUpdate {
  title: string;
  start_on: string | null;
  surcharge_percent: number;
  vehicles: { type: string; count: number }[];
  figures: SectionFigures;
  /** Von und Nach, nur ohne Route */
  pickup_place?: string | null;
  destination?: string | null;
  tour?: TourPayload;
  trip_kind?: TripKindValue;
  one_way?: boolean;
  abroad?: boolean;
  drivers?: number;
}

/** Antwort von „Angebot erstellen / aktualisieren“: der Entwurf und die Titel der neu berechneten Strecken. */
export interface QuoteResult {
  id: string;
  created: boolean;
  updated: string[];
}

@Injectable({ providedIn: 'root' })
export class JourneyService {
  private http = inject(HttpClient);
  private base = '/api/journeys';

  list(q: string, page: number, view: JourneyView) {
    let params = new HttpParams().set('page', page).set('view', view);
    if (q.trim()) params = params.set('q', q.trim());
    return this.http.get<JourneyPage>(this.base, { params });
  }

  get(id: string) {
    return this.http.get<JourneyDetail>(`${this.base}/${id}`);
  }

  /** Neue Reise von Hand planen (Titel, freiwillig Kunde); Strecken kommen danach auf der Reise hinzu. */
  create(title: string, customerId: string | null) {
    return this.http.post<JourneyDetail>(this.base, { title, customer_id: customerId });
  }

  /** Name und Kunde der Reise ändern. */
  update(id: string, data: { title: string; customer_id?: string | null }) {
    return this.http.put<JourneyDetail>(`${this.base}/${id}`, data);
  }

  /** Die Reise umbenennen: Nur der Name ändert sich, er steht auf keinem Beleg. */
  rename(id: string, title: string) {
    return this.update(id, { title });
  }

  /** Eine Reise ohne festgeschriebene Belege löschen. */
  remove(id: string) {
    return this.http.delete<{ message: string }>(`${this.base}/${id}`);
  }

  cancellationPreview(id: string) {
    return this.http.get<CancellationPreview>(`${this.base}/${id}/cancellation`);
  }

  /** Reise absagen: Die offenen Fahrtaufträge gelten mit ab, Belege bleiben. */
  cancel(id: string, date: string, reason: string) {
    return this.http.post<JourneyDetail>(`${this.base}/${id}/cancel`, { date, reason }, busy('Reise wird abgesagt …'));
  }

  /** Absage zurücknehmen. */
  reactivate(id: string) {
    return this.http.post<JourneyDetail>(`${this.base}/${id}/reactivate`, {});
  }

  /** Eine Fahrt hinzufügen; `ride`: nach Strecke geht es mit der Planung dieses Busses weiter. */
  addRide(id: string, body: RideBody) {
    return this.http.post<JourneyDetail & { ride?: { id: string; by_route: boolean } }>(`${this.base}/${id}/rides`, body);
  }

  /** Eine Fahrt mit Festpreis ändern. */
  updateRide(id: string, sectionId: string, body: RideBody) {
    return this.http.put<JourneyDetail & { ride?: { id: string; by_route: boolean } }>(`${this.base}/${id}/rides/${sectionId}`, body);
  }

  addSection(id: string, body: SectionBody) {
    return this.http.post<JourneyDetail>(`${this.base}/${id}/sections`, body);
  }

  getSection(id: string, sectionId: string) {
    return this.http.get<SectionEditData>(`${this.base}/${id}/sections/${sectionId}`);
  }

  /** Eine Strecke ändern; das Angebot zieht mit „Angebot aktualisieren“ nach. */
  updateSection(id: string, sectionId: string, body: Partial<SectionUpdate>) {
    return this.http.put<JourneyDetail>(`${this.base}/${id}/sections/${sectionId}`, body);
  }

  /** Die geplante Strecke eines Busses für andere Busse übernehmen, auf Wunsch mit `extra` Bussen mehr. */
  copySection(id: string, sectionId: string, sections: string[], extra: number) {
    return this.http.post<JourneyDetail>(`${this.base}/${id}/sections/${sectionId}/copy`, { sections, extra });
  }

  removeSection(id: string, sectionId: string) {
    return this.http.delete<JourneyDetail>(`${this.base}/${id}/sections/${sectionId}`);
  }

  /**
   * Angebot erstellen, Entwurf aktualisieren (nur neue und geänderte Strecken neu berechnen) oder eine neue Fassung von Angebot oder
   * Auftrag beginnen, je nach `QuoteStatus.action`. `auftragsbestaetigung`: ohne Angebot gleich bestätigen.
   */
  quote(id: string, type: 'angebot' | 'auftragsbestaetigung' = 'angebot') {
    return this.http.post<QuoteResult>(`${this.base}/${id}/quote`, { type }, busy(type === 'angebot' ? 'Angebot wird erstellt …' : 'Auftragsbestätigung wird erstellt …'));
  }
}
