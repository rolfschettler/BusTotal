import type { ChainDocument, DocumentTypeValue } from '../../core/document.service';
import { chainLine, chainStep, finalizeText } from './document-chain';

describe('Belege ohne Reise: Linienplan und nächster Schritt', () => {
  const doc = (type: DocumentTypeValue, over: Partial<ChainDocument> = {}): ChainDocument => ({
    id: type, type, number: 'X-1', status: 'festgeschrieben', cancelled: false, payment: null, contact_result: null, ...over,
  });
  const money = (state: string) => ({ payment: { state, open: '257.00', paid: '100.00', billed: '357.00' } as ChainDocument['payment'] });
  const line = (...docs: ChainDocument[]) => chainLine(docs).map((s) => `${s.label}:${s.state}`);
  const step = (id: string, docs: ChainDocument[], over = {}) => chainStep(docs, id, { canBook: true, tripOver: true, ...over });
  const offer = doc('angebot');
  const order = doc('auftragsbestaetigung');

  it('zeigt die Haltestellen ab dem ersten Beleg, die Anzahlung nur, wenn es sie gibt', () => {
    expect(line(offer)).toEqual(['Angebot:done', 'Auftrag:current', 'Rechnung:open', 'Rechnung bezahlt:open']);
    expect(line(offer, order, doc('anzahlung', money('offen')))).toEqual([
      'Angebot:done', 'Auftrag:done', 'Anzahlung bezahlt:current', 'Rechnung:open', 'Rechnung bezahlt:open']);
    expect(line(doc('rechnung', money('offen')))).toEqual(['Rechnung:done', 'Rechnung bezahlt:current']);
    expect(line(doc('rechnung', money('bezahlt')))).toEqual(['Rechnung:done', 'Rechnung bezahlt:done']);
  });

  it('hat keine aktuelle Haltestelle nach Absage oder Storno', () => {
    expect(line(doc('angebot', { contact_result: 'abgesagt' })).join()).not.toContain('current');
    expect(line(doc('rechnung', { cancelled: true }), doc('gutschrift')).join()).not.toContain('current');
  });

  it('führt vom Angebot zum Auftrag und beachtet die Antwort des Kunden', () => {
    expect(step('angebot', [offer])?.action?.kind).toBe('order');
    expect(step('angebot', [doc('angebot', { contact_result: 'zugesagt' })])?.text).toContain('hat zugesagt');
    const rejected = step('angebot', [doc('angebot', { contact_result: 'abgesagt' })]);
    expect(rejected?.done).toBeTrue();
    expect(rejected?.action).toBeUndefined();
  });

  it('führt von jedem Beleg zum vergessenen Entwurf', () => {
    const docs = [offer, order, doc('anzahlung', { status: 'entwurf', number: null })];
    for (const id of ['angebot', 'auftragsbestaetigung']) {
      expect(step(id, docs)?.action).toEqual(jasmine.objectContaining({ kind: 'open', label: 'Entwurf öffnen', target: { id: 'anzahlung', fragment: undefined } }));
    }
    expect(finalizeText('anzahlung')).toContain('Zahlung buchen');
  });

  it('führt zur offenen Anzahlung, danach zur Rechnung', () => {
    const open = [offer, order, doc('anzahlung', money('teilweise'))];
    expect(step('auftragsbestaetigung', open)?.action?.target).toEqual({ id: 'anzahlung', fragment: 'zahlungen' });
    expect(step('auftragsbestaetigung', open)?.text).toContain('257,00');
    expect(step('anzahlung', open)?.action?.kind).toBe('pay');
    expect(step('anzahlung', open, { canBook: false })?.action).toBeUndefined();

    const paid = [offer, order, doc('anzahlung', money('bezahlt'))];
    expect(step('auftragsbestaetigung', paid)?.action?.kind).toBe('invoice');
    expect(step('anzahlung', paid)?.action?.target?.id).toBe('auftragsbestaetigung');
  });

  it('stellt die offene Anzahlung vor den Rechnungsentwurf, denn der lässt sich erst danach festschreiben', () => {
    const invoice = doc('rechnung', { status: 'entwurf', number: null });
    const docs = [offer, order, doc('anzahlung', money('offen')), invoice];
    expect(step('anzahlung', docs)?.action?.kind).toBe('pay');
    expect(step('auftragsbestaetigung', docs)?.action?.target?.id).toBe('anzahlung');
    expect(step('auftragsbestaetigung', [offer, order, doc('anzahlung', money('bezahlt')), invoice])?.action?.label).toBe('Entwurf öffnen');
  });

  it('sagt vor der Fahrt, dass die Rechnung danach kommt', () => {
    expect(step('auftragsbestaetigung', [order], { tripOver: false })?.text).toContain('Nach der Fahrt');
    expect(step('auftragsbestaetigung', [order])?.text).toBe('Erstellen Sie die Rechnung.');
  });

  it('endet mit der bezahlten Rechnung und beginnt nach dem Storno wieder beim Auftrag', () => {
    expect(step('rechnung', [order, doc('rechnung', money('offen'))])?.action?.kind).toBe('pay');
    expect(step('rechnung', [order, doc('rechnung', money('guthaben'))])?.action?.label).toBe('Rückzahlung erfassen');
    expect(step('angebot', [offer, order, doc('rechnung', money('bezahlt'))])?.done).toBeTrue();
    expect(step('rechnung', [order, doc('rechnung', { cancelled: true }), doc('gutschrift')])?.action?.target?.id).toBe('auftragsbestaetigung');
    expect(step('rechnung', [doc('rechnung', { cancelled: true }), doc('gutschrift')])).toBeNull();
  });
});
