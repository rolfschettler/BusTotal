import { HttpClient, HttpParams } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { MailFormat, SentMail } from './mail.service';
import { busy } from './busy.service';
import { Page } from './customer.service';
import type { JourneyState, JourneyTripOrderRow, QuoteStatus, RouteCheck } from './journey.service';

export type DocumentTypeValue = 'angebot' | 'auftragsbestaetigung' | 'anzahlung' | 'rechnung' | 'gutschrift';

const DOCUMENT_LABELS: Record<DocumentTypeValue, string> = {
  angebot: 'Angebot', auftragsbestaetigung: 'Auftragsbestätigung', anzahlung: 'Anzahlungsrechnung', rechnung: 'Rechnung', gutschrift: 'Gutschrift',
};

export interface DocumentTypeInfo {
  value: DocumentTypeValue;
  label: string;
  /** Rechnung im steuerlichen Sinn (strenge Pflichtangaben) */
  invoice: boolean;
  convertible_to: DocumentTypeValue[];
}

/** Fahrtart einer Position: bestimmt den Steuersatz der Beförderung (Gelegenheitsverkehr 19 %, Linie und Schule ermäßigt bis 50 km). */
export type TripKindValue = 'gelegenheit' | 'linie' | 'schule' | 'sonstig';

export interface DocumentLine {
  id?: string;
  title: string;
  description: string | null;
  quantity: number | string;
  unit: string;
  /** leer bei Positionen, die keine Fahrt sind, und bei alten Belegen */
  trip_kind?: TripKindValue | null;
  unit_price: number | string;
  tax_rate: number | string;
  tax_note: string | null;
  /** Strecke (Abschnitt der Reise) und Fahrzeugtyp, zu denen die Position gehört; das Formular reicht sie nur durch */
  journey_section_id?: string | null;
  vehicle_type?: string | null;
  /** Herkunft aus der Rückerfassung; das Formular reicht sie nur durch */
  source_ref?: string | null;
  /** vom Server berechnet */
  net_amount?: string;
}

/** Absender oder Empfänger, so wie sie beim Festschreiben kopiert wurden. */
export interface DocumentParty {
  name: string;
  company_name?: string | null;
  first_name?: string | null;
  last_name?: string | null;
  street: string | null;
  postal_code: string | null;
  city: string | null;
  country: string | null;
  customer_number?: string;
  debitor_number?: number | null;
  vat_id?: string | null;
  tax_number?: string | null;
}

export interface TaxSummaryRow {
  rate: string;
  net: string;
  tax: string;
}

export interface DocumentDeduction {
  document_id: string;
  number: string;
  document_date: string | null;
  net: string;
  tax: string;
  gross: string;
  /** Betrag der Anzahlungsrechnung; mehr als `gross`, wenn nur ein Teil bezahlt wurde (fehlt bei älteren Belegen) */
  billed?: string;
  /** Netto und Steuer je Satz (fehlt bei älteren Belegen) */
  rates?: (TaxSummaryRow & { gross: string })[];
}

/** Eine Anzahlung, die vor dem Festschreiben der Rechnung zu klären ist. */
export interface AdvanceHint {
  document_id: string;
  number: string | null;
  billed: string;
  paid: string;
}

/** Festpreis, oder Abrechnung nach den gefahrenen Kilometern */
export type PriceMode = 'fest' | 'km';

/** Ein Vorschlag aus der Rückerfassung für den Rechnungsentwurf. */
export interface TripSuggestion {
  ref: string;
  kind: 'km' | 'extra' | 'cost' | 'abroad';
  title: string;
  detail: string;
  /** null: In der Rückerfassung fehlt der Betrag */
  net: string | null;
  takeable: boolean;
  note: string | null;
  order_id?: string;
  /** Fahrt ins Ausland: km im Ausland (null ohne Grenzstände) und km der Beförderung */
  quantity?: string | null;
  total?: string;
}

/** Was vor dem Festschreiben aus der Fahrt noch zu klären ist. */
export interface TripCheck {
  /** Fahrt ins Ausland: ohne Rückerfassung kein Festschreiben */
  required?: boolean;
  /** Fahrt nach Strecke: Ohne die gefahrenen Kilometer gibt es keine Rechnung */
  by_route?: boolean;
  open_orders: { id: string; number: string | null; title: string; bus_no: number; status: string; date_from: string | null;
    /** Die Fahrt kommt erst noch: ab diesem Tag lässt sie sich erfassen, sonst null */
    report_from?: string | null }[];
  suggestions: TripSuggestion[];
  hints: string[];
}

/** Zahlstand einer Rechnung oder Anzahlungsrechnung (aus den Zahlungsbuchungen, der Beleg selbst bleibt unverändert). */
export interface PaymentSummary {
  /** Zu zahlen (Brutto minus Anzahlungen) */
  payable: string;
  paid: string;
  open: string;
  /** `erledigt`: Anzahlung, deren Rest eine Rechnung nicht mehr fordert. `guthaben`: Die Rechnung schuldet dem Kunden Geld. */
  state: 'offen' | 'teilweise' | 'bezahlt' | 'storniert' | 'erledigt' | 'guthaben';
  /** noch zurückzuzahlendes Guthaben */
  credit?: string;
  /** Rechnung, die diese Anzahlung abzieht: Dann sind ihre Buchungen gesperrt */
  settled_by?: { id: string; number: string } | null;
  /** noch etwas offen und die Fälligkeit liegt vor heute */
  overdue: boolean;
}

export interface Payment {
  id: string;
  kind: 'eingang' | 'rueckzahlung';
  paid_on: string;
  amount: string;
  method: string;
  reference: string | null;
  note: string | null;
  cancelled_at: string | null;
  cancel_reason: string | null;
}

export interface PaymentsResponse {
  payments: Payment[];
  summary: PaymentSummary | null;
  kinds: { value: Payment['kind']; label: string }[];
  methods: { value: string; label: string }[];
}

export interface PaymentInput {
  kind?: Payment['kind'];
  paid_on: string;
  amount: number;
  method?: string;
  reference?: string | null;
  note?: string | null;
}

export interface BusDocument {
  price_mode?: PriceMode;
  /** unterwegs bar an den Fahrer bezahlt (Rechnungen) */
  cash_paid?: string;
  /** nur beim Rechnungsentwurf eines Auftrags mit Fahrtaufträgen */
  trip_check?: TripCheck | null;
  /** Monatsrechnung (Entwurf): Zahl der Fahrten in der Anlage „Fahrtenliste“ */
  regular_trips?: number;
  /** Monatsrechnung (festgeschrieben): die Fahrtenliste der Anlage */
  trip_list?: { date: string }[] | null;
  id: string;
  type: DocumentTypeValue;
  status: 'entwurf' | 'festgeschrieben';
  number: string | null;
  customer_id: string | null;
  source_id: string | null;
  cancels_id: string | null;
  cancelled_by_id: string | null;
  seller: DocumentParty | null;
  recipient: DocumentParty | null;
  subject: string | null;
  intro_text: string | null;
  footer_text: string | null;
  notes: string | null;
  document_date: string | null;
  service_date_from: string | null;
  service_date_to: string | null;
  /** Angebot oder Auftrag von Hand (ohne geplante Strecke): wo der Bus bereitsteht und wohin es geht; sonst null */
  by_hand?: ({ pickup_place: string | null; destination: string | null } & Partial<FixedTrip>) | null;
  /** Gehört zu einer Fahrt mit Festpreis: Die Preisart steht fest */
  fixed_price?: boolean;
  /** Reise aus einzelnen Fahrten: Preise und Tage stehen an ihren Fahrten */
  collection?: boolean;
  /** Der Beleg enthält Festpreise und Fahrten nach Strecke */
  mixed_prices?: boolean;
  /** Gehört zu einer Fahrt nach Strecke: Abgerechnet wird nach gefahrenen Kilometern, das steht fest */
  by_route?: boolean;
  payment_term_days: number | null;
  due_date: string | null;
  currency: string;
  net_total: string;
  tax_total: string;
  gross_total: string;
  tax_summary: TaxSummaryRow[] | null;
  /** Schlussrechnung: abgezogene Anzahlungen (getrennt ausgewiesen, nicht in den Positionen) */
  deductions: DocumentDeduction[] | null;
  deduction_net: string;
  deduction_tax: string;
  deduction_gross: string;
  /** Brutto minus Anzahlungen */
  payable_total: string;
  finalized_at: string | null;
  /** Häkchen „an den Kunden verschickt“ (Rechnungen, Anzahlungs- und Stornorechnungen): wann und von wem gesetzt */
  sent_at?: string | null;
  sent_by_name?: string | null;
  /** Versandverlauf, neueste Mail zuerst */
  mails?: SentMail[];
  lines?: DocumentLine[];
  /** Prüfhinweise zum Steuersatz (nur Warnungen, vom Server bei Anzeige und Speichern berechnet) */
  warnings?: string[];
  /** Zahlstand; nur bei festgeschriebenen Rechnungen und Anzahlungsrechnungen, sonst null */
  payment?: PaymentSummary | null;
  /** E-Rechnung: Format der archivierten XML (`xrechnung`), null solange es keine gibt */
  einvoice_format?: string | null;
  /** So geht der festgeschriebene Beleg per E-Mail hinaus */
  mail_format?: MailFormat | null;
  /** Fahrtbeschreibung, wie sie beim Festschreiben galt (nur festgeschriebene Belege mit Strecken, sonst null) */
  tour_snapshot?: TourSnapshot | null;
  /** Reise des Belegs (null nur bei Rechnungen ohne Reise) mit allen Belegen der Reise in Reihenfolge der Anlage */
  journey?: DocumentJourney | null;
  /** Neuere Fassung, die dieses Angebot oder diese Auftragsbestätigung ersetzt */
  replaced_by?: { id: string; number: string | null } | null;
  /** Auftrag mit „Stornieren und neu“ storniert: der Grund */
  cancel_reason?: string | null;
  /** Entwurf aus „Stornieren und neu“: der stornierte Auftrag, an dessen Stelle er tritt */
  restarts?: { id: string; number: string } | null;
  customer?: {
    /** Der Kunde bekommt E-Rechnungen: Beim Festschreiben entsteht zusätzlich die XRechnung */
    einvoice?: boolean;
    id: string; customer_number: string; display_name: string;
    company_name?: string | null; first_name?: string | null; last_name?: string | null; postal_code?: string | null; city?: string | null;
  } | null;
  source?: { id: string; type: DocumentTypeValue; number: string | null } | null;
  cancelled_by?: { id: string; number: string | null } | null;
  /** Arten, die es aus diesem Beleg nur einmal geben darf, mit dem schon vorhandenen Beleg (statt der Taste „erstellen“) */
  existing_followups?: Partial<Record<DocumentTypeValue, { id: string; number: string | null; status: string; payment?: { state: string; open: string; paid: string; billed: string } }>>;
  /** Nur im Rechnungsentwurf: offene Anzahlungen des Auftrags */
  advance_check?: {
    open: (AdvanceHint & { state: 'entwurf' | 'offen' | 'teilweise' })[];
    /** Stornierte Anzahlungen mit Geld, das noch nicht zurückgezahlt ist (nur Hinweis) */
    refunds?: { document_id: string; type?: 'anzahlung' | 'rechnung'; number: string | null; amount: string }[];
  };
}

/** Auftrag eines Kunden ohne festgeschriebene Rechnung (Hinweis unter „Rechnung ohne Fahrt“). */
export interface OpenOrder {
  id: string;
  number: string;
  subject: string | null;
  service_date_from: string | null;
  gross_total: string;
  invoice_draft_id: string | null;
}

/** Vereinbarung einer Fahrt mit Festpreis, im Entwurf änderbar */
export interface FixedTrip {
  one_way: boolean;
  abroad: boolean;
  vehicle_type: string | null;
  vehicle_type_label: string | null;
  buses: number;
}

export interface DocumentInput {
  type?: DocumentTypeValue;
  customer_id: string | null;
  subject: string | null;
  intro_text: string | null;
  footer_text: string | null;
  notes: string | null;
  document_date: string | null;
  service_date_from: string | null;
  service_date_to: string | null;
  /** nur bei einem Beleg von Hand */
  pickup_place?: string | null;
  destination?: string | null;
  one_way?: boolean;
  abroad?: boolean;
  vehicle_type?: string;
  buses?: number;
  payment_term_days: number | null;
  lines: DocumentLine[];
}

@Injectable({ providedIn: 'root' })
export class DocumentService {
  private http = inject(HttpClient);
  private base = '/api/documents';

  list(opts: { q: string; customerId?: string; type: string; status: string; page: number; sort?: string; dir?: 'asc' | 'desc'; locate?: string | null }) {
    let params = new HttpParams().set('page', opts.page);
    if (opts.q) params = params.set('q', opts.q);
    if (opts.customerId) params = params.set('customer_id', opts.customerId);
    if (opts.type) params = params.set('type', opts.type);
    if (opts.status) params = params.set('status', opts.status);
    if (opts.locate) params = params.set('locate', opts.locate);
    else if (opts.sort) params = params.set('sort', opts.sort).set('dir', opts.dir ?? 'desc');
    return this.http.get<Page<BusDocument>>(this.base, { params });
  }

  types() {
    return this.http.get<DocumentTypeInfo[]>(`${this.base}/types`);
  }
  get(id: string) {
    return this.http.get<BusDocument>(`${this.base}/${id}`);
  }
  create(data: DocumentInput) {
    return this.http.post<BusDocument>(this.base, data);
  }
  update(id: string, data: DocumentInput) {
    return this.http.put<BusDocument>(`${this.base}/${id}`, data);
  }
  /** PDF des Belegs (wird bei jedem Abruf neu erzeugt) */
  pdf(id: string) {
    return this.http.get(`${this.base}/${id}/pdf`, { responseType: 'blob' });
  }
  /** E-Rechnung (XRechnung-XML) eines festgeschriebenen Belegs; entsteht beim ersten Abruf, falls es noch keine gibt. */
  zugferd(id: string) {
    return this.http.get(`${this.base}/${id}/zugferd`, { responseType: 'blob' });
  }

  /** E-Rechnung nachträglich erstellen, ohne Download */
  createEInvoice(id: string) {
    return this.http.post<BusDocument>(`${this.base}/${id}/einvoice`, {});
  }

  einvoice(id: string) {
    return this.http.get(`${this.base}/${id}/einvoice`, { responseType: 'blob' });
  }
  remove(id: string) {
    return this.http.delete(`${this.base}/${id}`);
  }
  openOrders(customerId: string) {
    return this.http.get<OpenOrder[]>(`${this.base}/open-orders`, { params: new HttpParams().set('customer_id', customerId) });
  }
  /** `accept_partial_advance`: Antwort „Nur den bezahlten Betrag abziehen“ (nur bei Rechnungen). */
  finalize(id: string, type: DocumentTypeValue, confirmed: { accept_partial_advance?: boolean; without_trip_values?: boolean } = {}) {
    const detail = type === 'auftragsbestaetigung' ? 'Das PDF und die Fahrtaufträge werden erstellt.' : 'Das PDF wird erstellt und abgelegt.';
    return this.http.post<BusDocument>(`${this.base}/${id}/finalize`, confirmed, busy(`${DOCUMENT_LABELS[type]} wird festgeschrieben …`, detail));
  }
  /** Vorschlag aus der Rückerfassung übernehmen; `price` (brutto) nur, wenn dort der Betrag fehlt. */
  takeTripLine(id: string, ref: string, value: { price?: number; km?: number } = {}) {
    return this.http.post<BusDocument>(`${this.base}/${id}/trip-lines`, { ref, ...value });
  }
  /** Häkchen „an den Kunden verschickt“ */
  setSent(id: string, sent: boolean) {
    return this.http.put<BusDocument>(`${this.base}/${id}/sent`, { sent });
  }
  cancel(id: string) {
    return this.http.post<BusDocument>(`${this.base}/${id}/cancel`, {}, busy('Beleg wird storniert …', 'Die Stornorechnung wird erstellt und abgelegt.'));
  }
  /** `percent` gilt nur für die Anzahlungsrechnung (Anteil am Auftrag, Vorbelegung 30). */
  convert(id: string, type: DocumentTypeValue, percent?: number) {
    return this.http.post<BusDocument>(`${this.base}/${id}/convert`, percent ? { type, percent } : { type }, busy(`${DOCUMENT_LABELS[type]} wird erstellt …`));
  }

  // ---------- Zahlungen (Rechnungen und Anzahlungsrechnungen) ----------

  contacts(id: string) {
    return this.http.get<ContactsResponse>(`${this.base}/${id}/contacts`);
  }
  addContact(id: string, data: { contacted_on: string; channel: string; result: string; note: string | null; follow_up_on: string | null }) {
    return this.http.post<ContactsResponse>(`${this.base}/${id}/contacts`, data);
  }

  payments(id: string) {
    return this.http.get<PaymentsResponse>(`${this.base}/${id}/payments`);
  }
  addPayment(id: string, data: PaymentInput) {
    return this.http.post<PaymentsResponse>(`${this.base}/${id}/payments`, data);
  }
  /** Buchung stornieren (nie löschen); der Grund ist Pflicht. */
  /** „Stornieren und neu“: storniert den Auftrag mit seinen Fahrtaufträgen; zurück kommt der neue Entwurf */
  restart(id: string, reason: string) {
    return this.http.post<{ id: string }>(`${this.base}/${id}/restart`, { reason }, busy('Auftrag wird storniert …', 'Danach öffnet sich der neue Entwurf.'));
  }

  cancelPayment(id: string, paymentId: string, reason: string) {
    return this.http.post<PaymentsResponse>(`${this.base}/${id}/payments/${paymentId}/cancel`, { reason });
  }
}

/** Ein Beleg in der Kette der Reise */
export interface JourneyDocument {
  id: string;
  type: DocumentTypeValue;
  number: string | null;
  status: 'entwurf' | 'festgeschrieben';
  /** gilt nicht mehr: storniert oder durch eine neuere Fassung ersetzt */
  cancelled: boolean;
  replaced: boolean;
  gross_total: string;
  /** nur bei festgeschriebenen Rechnungen und Anzahlungsrechnungen */
  payment_state: PaymentSummary['state'] | null;
  /** Häkchen „an den Kunden verschickt“ */
  sent_at?: string | null;
}

/** Stand eines Belegs in einem Wort, mit der Farbe seines Abzeichens */
export function documentState(d: Pick<JourneyDocument, 'status' | 'cancelled' | 'replaced' | 'payment_state' | 'sent_at'>): { text: string; badge: string } {
  if (d.status === 'entwurf') return { text: 'Entwurf', badge: 'text-bg-warning' };
  if (d.replaced) return { text: 'Ersetzt', badge: 'text-bg-secondary' };
  if (d.cancelled) return { text: 'Storniert', badge: 'text-bg-secondary' };
  switch (d.payment_state) {
    case 'offen': return !d.sent_at ? { text: 'Noch nicht verschickt', badge: 'text-bg-warning' } : { text: 'Nicht bezahlt', badge: 'text-bg-warning' };
    case 'teilweise': return { text: 'Teilweise bezahlt', badge: 'text-bg-warning' };
    case 'guthaben': return { text: 'Guthaben offen', badge: 'text-bg-warning' };
    case 'bezahlt': return { text: 'Bezahlt', badge: 'text-bg-success' };
    case 'erledigt': return { text: 'Verrechnet', badge: 'text-bg-success' };
    default: return { text: 'Festgeschrieben', badge: 'text-bg-success' };
  }
}

/** Die Reise eines Belegs: Titel, Zeitraum, alle ihre Belege und Fahrtaufträge. */
export interface DocumentJourney {
  id: string;
  title: string;
  date_from: string | null;
  date_to: string | null;
  /** Die Strecken der Reise in Reihenfolge, mit dem Fahrzeugbedarf */
  sections: JourneySectionInfo[];
  documents: JourneyDocument[];
  trip_orders: JourneyTripOrders;
  trip_order_list: JourneyTripOrderRow[];
  route_check: RouteCheck[];
  quote: QuoteStatus;
  state: JourneyState;
  cancelled_on?: string | null;
  cancel_reason?: string | null;
}

/** Die Fahrtaufträge einer Reise im Überblick. */
export interface JourneyTripOrders {
  count: number;
  to_plan: number;
  planned: number;
  issued: number;
  /** rückerfasst */
  done: number;
  /** mit der Reise abgesagt */
  cancelled: number;
}

export type SectionKindValue = 'hinfahrt' | 'vor_ort' | 'rueckfahrt';

export interface JourneySectionInfo {
  id: string;
  kind: SectionKindValue;
  kind_label: string;
  title: string;
  /** nur bei einer einzelnen Fahrt nach Strecke */
  bus_no?: number | null;
  trip_id: string | null;
  /** Eigene Angaben einer Strecke ohne Tour (etwa einer Fahrt vor Ort), sonst null */
  own?: OwnFigures | null;
  vehicles: { type: string | null; label: string | null; count: number }[];
}

/** Kilometer, Fahrzeit (Sekunden) und Tage einer Strecke ohne Tour aus dem Archiv. */
export interface OwnFigures {
  loaded_km: number;
  drive_s: number;
  days: number;
}

/** Die beim Festschreiben festgehaltene Fahrtbeschreibung eines Belegs. Spätere Änderungen am Tour-Archiv ändern sie nicht. */
export interface TourSnapshot {
  created_at: string;
  sections: {
    section_id: string;
  bus_no?: number | null;
    /** Tage der Fahrt, nur bei einer Reise aus einzelnen Fahrten */
    date_from?: string | null;
    date_to?: string | null;
    kind: SectionKindValue;
    kind_label: string;
    title: string;
    vehicles: { type: string | null; label: string | null; count: number }[];
    /** Strecke ohne Tour: die eingegebenen Zahlen */
    own?: OwnFigures | null;
    /** Abholort und Ziel einer Strecke ohne Route; mit Route stehen sie in den Halten */
    pickup_place?: string | null;
    destination?: string | null;
    trip: {
      title: string;
      trip_kind_label: string;
      loaded_km: number;
      empty_km: number;
      drive_s: number;
      elapsed_s: number;
      days: number;
      round_trip: boolean;
      stops: { label: string; dwell_minutes: number; driver_free: boolean }[];
      legs: { from: string; to: string; distance_m: number; duration_s: number; empty: boolean }[];
    } | null;
  }[];
}

// ---------- Kontakte zum Angebot (Nachfassen) ----------

export interface ContactNote {
  id: string;
  contacted_on: string;
  channel: 'telefon' | 'email' | 'persoenlich';
  result: 'offen' | 'zugesagt' | 'abgesagt';
  note: string | null;
  follow_up_on: string | null;
  by: string | null;
}

export interface ContactsResponse {
  notes: ContactNote[];
  channels: { value: string; label: string }[];
  results: { value: string; label: string }[];
  follow_up_days: number;
}

/** Beleg ohne Fahrt (Rechnung ohne Fahrt und ihr Storno): keine Reise und keine regelmäßigen Fahrten dahinter, also auch keine Abreise. */
export const isWithoutTrip = (d: BusDocument): boolean =>
  !d.journey && !d.regular_trips && !d.trip_list?.length && d.type !== 'angebot' && d.type !== 'auftragsbestaetigung';
