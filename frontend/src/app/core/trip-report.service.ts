import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { TripOrder, TripOrderStatus } from './trip-order.service';

export interface ReportTime {
  event: string;
  date: string | null;
  place: string | null;
  time: string | null;
  km: number | null;
  /** Art der Strecke bis zu dieser Zeile */
  leg: 'betriebshof' | 'befoerderung' | 'leerfahrt' | null;
}

export interface ReportBorder {
  country: string;
  km_in: number | null;
  km_out: number | null;
  source: 'fahrer' | 'tachograph' | 'navigation';
}

export interface ReportExtra {
  title: string;
  quantity: string | null;
  place: string | null;
  amount: number | string | null;
  payment: 'bar' | 'rechnung';
  tax_rate: number | string;
}

export interface ReportCost {
  category: string;
  amount: number | string | null;
  receipt_no: string | null;
  travel_service: boolean;
  charge_customer: boolean;
}

/** Eine Strecke des Auftrags mit ihren Zeiten und Kilometern. */
export interface ReportLeg {
  id: string;
  title: string;
  date_from: string | null;
  date_to: string | null;
  times: ReportTime[];
  /** geplante Zeit je Ereignis, "TT.MM.JJJJ HH:MM" */
  planned_times: Record<string, string>;
  planned_km: number | null;
}

/** Was das Formular speichert. */
export interface ReportInput {
  /** Fremdunternehmer nach Strecke: gefahrene Kilometer, wenn er keine km-Stände nennt */
  driven_km?: number | null;
  actual_passengers: string | null;
  report_notes: string | null;
  legs: { id: string; times: ReportTime[] }[];
  borders: ReportBorder[];
  extras: ReportExtra[];
  costs: ReportCost[];
}

export interface TripReportOrder {
  id: string;
  number: string | null;
  title: string;
  bus_no: number;
  status: TripOrderStatus;
  status_label: string;
  cancelled_at: string | null;
  billing_status: string;
  billing_document?: { id: string; number: string | null } | null;
  date_from: string | null;
  date_to: string | null;
  journey_id: string | null;
  customer: string | null;
  customer_id?: string | null;
  vehicle: string | null;
  external_company: string | null;
  drivers: string[];
  passengers: string | null;
  /** Erst nach dem Abschließen: Rechnung oder Zahlung */
  next_step?: TripOrder['next_step'];
}

export interface TripReportData {
  order: TripReportOrder;
  report: Omit<ReportInput, 'legs'> & {
    legs: ReportLeg[];
    saved: boolean;
    /** Fahrt ins Ausland: Grenze und km-Stand beim Ein- und Ausstieg sind Pflicht */
    abroad?: boolean;
    /** Fremdunternehmer nach Strecke: Das Feld „Gefahrene Kilometer“ wird gebraucht */
    asks_driven_km?: boolean;
    editable: boolean;
    /** was für „erledigt“ noch fehlt */
    missing: string[];
    /** Ausflug mit dem Bus einer Hin- und Rückfahrt: Erfasst wird in deren Auftrag */
    main_order?: { id: string; number: string | null; title: string } | null;
    /** die leeren Pflichtfelder: Name im Formular („legs.0.times.0.km“) und Text am Feld */
    missing_fields: Record<string, string>;
    /** Der letzte Fahrttag ist erreicht: Was fehlt, ist ein Fehler */
    due: boolean;
    warnings: string[];
  };
  choices: {
    categories: { value: string; label: string; travel_service: boolean; charge_customer: boolean }[];
    default_tax_rate: number;
    tax_rates: number[];
  };
}

@Injectable({ providedIn: 'root' })
export class TripReportService {
  private http = inject(HttpClient);
  private url = (id: string, suffix = '') => `/api/trip-orders/${id}/report${suffix}`;

  get(id: string) {
    return this.http.get<TripReportData>(this.url(id));
  }

  save(id: string, data: ReportInput) {
    return this.http.put<TripReportData>(this.url(id), data);
  }

  complete(id: string) {
    return this.http.post<TripReportData>(this.url(id, '/complete'), {});
  }

  /** „Erledigt“ zurücknehmen: wieder „ausgegeben“, die Eingaben bleiben. */
  reopen(id: string) {
    return this.http.post<TripReportData>(this.url(id, '/reopen'), {});
  }
}
