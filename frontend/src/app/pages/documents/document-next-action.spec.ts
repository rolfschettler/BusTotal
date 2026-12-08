import { DocumentSituation, documentNextAction } from './document-next-action';

describe('Nächster Schritt im Beleg', () => {
  const trips = { count: 1, to_plan: 1, planned: 0, issued: 0, done: 0, cancelled: 0 } as DocumentSituation['tripOrders'];
  const at = (over: Partial<DocumentSituation>) =>
    documentNextAction({
      type: 'angebot', draft: true, blocked: false, dirty: false, hasCustomer: true, canFinalize: true, finalizeBlocked: false, abroadOpen: false, canPlan: true,
      orderMissing: false, tripOrders: null, paymentState: null, ...over,
    })?.kind ?? null;

  it('führt den Entwurf vom Kunden über das Speichern zum Festschreiben', () => {
    expect(at({ hasCustomer: false, dirty: true })).toBe('customer');
    expect(at({ dirty: true })).toBe('save');
    expect(at({})).toBe('finalize');
    expect(at({ canFinalize: false })).toBeNull();
    // Solange Anzahlung oder Fahrt zu klären sind, führt nichts zum Festschreiben; Speichern bleibt möglich
    expect(at({ finalizeBlocked: true })).toBeNull();
    expect(at({ finalizeBlocked: true, dirty: true })).toBe('save');
    // Offene Auslandsaufteilung: Der Satz dazu ersetzt die Taste
    expect(at({ abroadOpen: true })).toBeNull();
  });

  it('führt nach dem Festschreiben zum Auftrag, zu den Fahrtaufträgen und zur Zahlung', () => {
    expect(at({ draft: false, orderMissing: true })).toBe('order');
    expect(at({ draft: false, type: 'auftragsbestaetigung', tripOrders: trips })).toBe('trips');
    expect(at({ draft: false, type: 'auftragsbestaetigung', tripOrders: trips, canPlan: false })).toBeNull();
    expect(at({ draft: false, type: 'anzahlung', paymentState: 'offen' })).toBe('pay');
    expect(at({ blocked: true })).toBeNull();
    expect(at({ draft: false, type: 'rechnung', paymentState: 'guthaben' })).toBe('pay');
    expect(at({ draft: false, type: 'anzahlung', paymentState: 'erledigt' })).toBeNull();
  });
});
