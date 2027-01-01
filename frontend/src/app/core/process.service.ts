import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { NameParts } from '../shared/customer-name.component';
import { TripStep } from './trip-order.service';
import { DocumentTypeValue, PaymentSummary } from './document.service';

export type ProcessView = 'laufende' | 'zu_tun' | 'nachfassen' | 'abgeschlossen' | 'abgesagt' | 'alle';
/** „next“: nächste Abfahrt zuerst (Vorgabe) */
export type ProcessSort = 'next' | 'departure' | 'customer';

export interface ProcessDocument {
  id: string;
  type: DocumentTypeValue;
  number: string | null;
  status: 'entwurf' | 'festgeschrieben';
  /** storniert oder durch eine neuere Fassung ersetzt */
  cancelled: boolean;
  replaced?: boolean;
  subject: string | null;
  document_date: string | null;
  gross_total: string;
  payment: PaymentSummary | null;
  due_date?: string | null;
  /** Häkchen „an den Kunden verschickt“ */
  sent_at?: string | null;
  /** Letzter Kontakt zum Angebot: Reaktion des Kunden und Wiedervorlage */
  contact?: { result: 'offen' | 'zugesagt' | 'abgesagt'; contacted_on: string; follow_up_on: string | null } | null;
}

/** Überblick je Vorgang: was zu tun ist und was nachgefasst werden muss (Regel im Server: ProcessAttention). */
export interface ProcessAttention {
  todo: string[];
  follow_up: { kind: 'angebot' | 'zahlung' | 'zahlung_bald'; text: string; days: number }[];
}

export interface ProcessTripOrder {
  id: string;
  number: string | null;
  status: 'entwurf' | 'disponiert' | 'ausgegeben' | 'erledigt';
  cancelled: boolean;
  /** Nächster Schritt wie in der Liste der Fahrtaufträge (Regel im Server: TripAttention) */
  step?: TripStep | null;
  date_from: string | null;
  date_to: string | null;
  vehicle: string | null;
  external_company: string | null;
  drivers: string[];
  /** Was im Fahrtauftrag noch fehlt, zum Beispiel „Uhrzeiten“, „Bus“ */
  missing?: string[];
}

/** Ein Vorgang: eine Reise (`journey`) oder eine Rechnung ohne Reise (`document`). */
export interface Process {
  id: string;
  kind: 'journey' | 'document';
  title: string | null;
  state: 'laufend' | 'abgeschlossen' | 'abgesagt';
  date_from: string | null;
  date_to: string | null;
  customer: NameParts | null;
  places: string[];
  /** Zahl der Strecken der Reise */
  sections_count: number;
  /** Einzelne Fahrt: Es gibt keine weitere Strecke dazu */
  single_trip?: boolean;
  documents: ProcessDocument[];
  trip_orders: ProcessTripOrder[];
  attention: ProcessAttention;
}

export interface ProcessPage {
  data: Process[];
  current_page: number;
  last_page: number;
  total: number;
  /** Treffer der Suche, die in der gewählten Ansicht nicht zu sehen sind */
  other_matches: number;
}

export interface ProcessQuery {
  q: string;
  view: ProcessView;
  from: string;
  to: string;
  sort: ProcessSort;
  dir: 'asc' | 'desc';
  page: number;
}

@Injectable({ providedIn: 'root' })
export class ProcessService {
  private http = inject(HttpClient);

  list(query: ProcessQuery) {
    let params = new HttpParams().set('view', query.view).set('page', query.page);
    if (query.q) params = params.set('q', query.q);
    if (query.from) params = params.set('from', query.from);
    if (query.to) params = params.set('to', query.to);
    if (query.sort !== 'next') params = params.set('sort', query.sort).set('dir', query.dir);
    return this.http.get<ProcessPage>('/api/processes', { params });
  }
}
