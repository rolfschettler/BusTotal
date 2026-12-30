import { JourneyDocument } from '../../core/document.service';
import { JourneyState, JourneyTripOrderRow } from '../../core/journey.service';
import { LineStep } from '../../shared/route-line.component';

/** Reise und Beleg liefern dieselben Angaben */
interface LineData {
  sections: unknown[];
  documents: JourneyDocument[];
  trip_order_list: JourneyTripOrderRow[];
  state: JourneyState;
}

const LABELS = ['Planung', 'Angebot', 'Auftrag', 'Fahrtauftrag', 'Rückerfassung', 'Rechnung', 'Bezahlt'];
/** Ab hier ist der Bus zurück: Bis zum Fahrtauftrag wird geplant, danach erfasst und abgerechnet. */
const AFTER_TRIP = LABELS.indexOf('Rückerfassung');

/**
 * Wo die Reise steht: je Haltestelle „erledigt“, „hier“ oder „offen“. Stornierte Belege und abgesagte Fahrten zählen nicht.
 * Ist eine spätere Haltestelle erreicht, gelten die früheren als erledigt. Eine abgesagte Reise hat keine aktuelle Haltestelle.
 */
export function journeyLine(j: LineData): LineStep[] {
  const valid = j.documents.filter((d) => !d.cancelled && d.status === 'festgeschrieben');
  const has = (type: string) => valid.some((d) => d.type === type);
  const trips = j.trip_order_list.filter((t) => !t.cancelled_at);
  const invoices = valid.filter((d) => d.type === 'rechnung');

  const reached = [
    j.sections.length > 0,
    // Ein Entwurf des Auftrags heißt: Das Angebot liegt hinter uns, auch nach „Stornieren und neu“
    has('angebot') || j.documents.some((d) => d.type === 'auftragsbestaetigung' && d.status === 'entwurf'),
    has('auftragsbestaetigung'),
    // Bus und Fahrer stehen fest, und jeder Fahrer hat seinen Auftrag
    trips.length > 0 && trips.every((t) => t.status === 'ausgegeben' || t.status === 'erledigt'),
    trips.length > 0 && trips.every((t) => t.status === 'erledigt'),
    invoices.length > 0,
    invoices.length > 0 && invoices.every((d) => d.payment_state === 'bezahlt'),
  ];
  // Abgeschlossen ohne Rechnung heißt: Der Kunde hat abgelehnt
  const done = j.state === 'abgeschlossen' && invoices.length ? LABELS.length - 1 : reached.lastIndexOf(true);

  return LABELS.map((label, i) => ({
    label,
    phase: i < AFTER_TRIP ? 'Vor der Fahrt' : 'Nach der Fahrt',
    state: i <= done ? 'done' : i === done + 1 && j.state === 'laufend' ? 'current' : 'open',
  }));
}
