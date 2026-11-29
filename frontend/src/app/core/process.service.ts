import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { NameParts } from '../shared/customer-name.component';
import { DocumentTypeValue, PaymentSummary } from './document.service';

export type ProcessView = 'laufende' | 'abgeschlossen' | 'abgesagt' | 'alle';
/** „next“: nächste Abfahrt zuerst (Vorgabe) */
export type ProcessSort = 'next' | 'departure' | 'customer';

export interface ProcessDocument {
  id: string;
  type: DocumentTypeValue;
  number: string | null;
  status: 'entwurf' | 'festgeschrieben';
  cancelled: boolean;
  subject: string | null;
  document_date: string | null;
  gross_total: string;
  payment: PaymentSummary | null;
}

export interface ProcessTripOrder {
  id: string;
  number: string | null;
  status: 'entwurf' | 'disponiert' | 'ausgegeben' | 'erledigt';
  cancelled: boolean;
  date_from: string | null;
  date_to: string | null;
  vehicle: string | null;
  external_company: string | null;
  drivers: string[];
}

/** Ein Vorgang: eine Reise (`journey`) oder eine Belegkette ohne Reise (`document`, ID = erster Beleg). */
export interface Process {
  id: string;
  kind: 'journey' | 'document';
  title: string | null;
  state: 'laufend' | 'abgeschlossen' | 'abgesagt';
  date_from: string | null;
  date_to: string | null;
  customer: NameParts | null;
  places: string[];
  documents: ProcessDocument[];
  trip_orders: ProcessTripOrder[];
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
