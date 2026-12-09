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
  /** Zeitpunkt (UTC, ISO); die Oberfläche zeigt und erfasst ihn in der Zeit des Browsers */
  departure_at: string | null;
  /** Bereitstellung: ab dieser Uhrzeit ("HH:MM") haben die Gäste Zugang zum Bus */
  staging_time: string | null;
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
  /** nur im Einzelabruf */
  warnings?: TripOrderWarning[];
  document_number?: string | null;
}

/** Was das Formular an den Server schickt. Fehlende Felder bleiben unverändert. */
export interface TripOrderInput {
  vehicle_id: string | null;
  external_company: string | null;
  external_plate: string | null;
  driver_id: string | null;
  driver2_id: string | null;
  date_from: string | null;
  date_to: string | null;
  departure_at: string | null;
  staging_time: string | null;
  passengers: string | null;
  boardings: TripOrderBoarding[];
  driver_note: string | null;
  notes: string | null;
  /** Begründung, nötig bei Änderungen nach dem Ausgeben */
  reason?: string | null;
}

/** Eine Serie regelmäßiger Fahrten: je Datum entsteht ein Fahrtauftrag. */
export interface SeriesInput {
  customer_id: string;
  title: string;
  unit_price: number;
  trip_kind: string;
  dates: string[];
  time: string | null;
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

  list(opts: { q: string; status: string; journeyId: string; page: number }) {
    let params = new HttpParams().set('page', opts.page);
    if (opts.q.trim()) params = params.set('q', opts.q.trim());
    if (opts.status) params = params.set('status', opts.status);
    if (opts.journeyId) params = params.set('journey_id', opts.journeyId);
    return this.http.get<Page<TripOrder>>(this.base, { params });
  }

  get(id: string) {
    return this.http.get<TripOrder>(`${this.base}/${id}`);
  }

  update(id: string, data: Partial<TripOrderInput>) {
    return this.http.put<TripOrder>(`${this.base}/${id}`, data);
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

/** Filter der Liste: die Stände und zusätzlich „Abgesagt“. */
export const TRIP_ORDER_STATUS: { value: TripOrderStatus | 'abgesagt' | 'zu_erfassen'; label: string }[] = [
  { value: 'zu_erfassen', label: 'Noch zu erfassen' },
  { value: 'entwurf', label: 'Zu disponieren' },
  { value: 'disponiert', label: 'Disponiert' },
  { value: 'ausgegeben', label: 'Ausgegeben' },
  { value: 'erledigt', label: 'Erledigt' },
  { value: 'abgesagt', label: 'Abgesagt' },
];

/** Farbe des Stand-Abzeichens: abgesagt = rot, offen = gelb, disponiert = blau, ausgegeben = grün, erledigt = grau */
export function statusBadge(order: { status: TripOrderStatus; cancelled_at?: string | null }): string {
  if (order.cancelled_at) return 'text-bg-danger';
  return { entwurf: 'text-bg-warning', disponiert: 'text-bg-info', ausgegeben: 'text-bg-success', erledigt: 'text-bg-secondary' }[order.status];
}
