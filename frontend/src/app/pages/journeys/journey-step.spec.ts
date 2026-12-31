import { StepData, journeyStep, paymentStep } from './journey-step';

describe('Nächster Schritt der Reise', () => {
  const all = { plan: true, book: true };
  const doc = (type: string, over: object = {}) => ({ id: type, type, number: 'X-1', status: 'festgeschrieben', cancelled: false, replaced: false, payment_state: null, sent_at: '2027-01-05T10:00:00Z', ...over });
  const trip = (over: object = {}) => ({ id: 't', title: 'Dresden', bus_no: 1, status: 'entwurf', cancelled_at: null, next_step: { step: 'einteilen', label: 'Disponieren', text: 'Bus fehlt' }, ...over });
  const quote = { draft_id: null, issued_id: null, sections: [], action: null, pending: 0, locked: null };
  const at = (over: object, rights = all) => journeyStep({ id: 'j', state: 'laufend', sections: [{}], documents: [], trip_order_list: [], quote, ...over } as unknown as StepData, rights);
  const ordered = [doc('angebot'), doc('auftragsbestaetigung')];

  it('führt von der ersten Strecke zum Angebot und zum Auftrag', () => {
    expect(at({ sections: [] })?.action?.link).toEqual(['/streckenplanung']);
    expect(at({})?.action?.label).toBe('Angebot erstellen');
    expect(at({}, { plan: false, book: true })?.action).toBeUndefined();
    expect(at({ documents: [doc('angebot', { status: 'entwurf' })] })?.action?.label).toBe('Angebot öffnen');
    expect(at({ documents: [...ordered, doc('rechnung', { status: 'entwurf' })] })?.action?.label).toBe('Rechnung öffnen');
    expect(at({ documents: [...ordered, doc('rechnung', { status: 'entwurf' })] }, { plan: true, book: false })?.text).toBe('Die Rechnung ist noch nicht festgeschrieben. Das machen Administrator oder Buchhaltung.');
    expect(at({ documents: [doc('angebot')] })?.action).toEqual(jasmine.objectContaining({ kind: 'order', documentId: 'angebot' }));
  });

  it('erst verschicken, dann auf die Zahlung warten', () => {
    const open = { payment_state: 'offen', sent_at: null };
    const invoice = [...ordered, doc('rechnung', open)];
    expect(at({ documents: invoice })?.text).toContain('noch nicht verschickt');
    expect(at({ documents: invoice }, { plan: true, book: false })?.action?.label).toBe('Rechnung öffnen');
    expect(at({ documents: [...ordered, doc('anzahlung', open)], trip_order_list: [trip()] })?.action?.label).toBe('Anzahlungsrechnung öffnen');
    expect(at({ documents: [...ordered, doc('rechnung', { ...open, sent_at: '2027-01-05' })] })?.action?.label).toBe('Zahlung erfassen');
    expect(at({ documents: [...ordered, doc('rechnung', { payment_state: 'bezahlt', sent_at: null })] })?.done).toBeTrue();
  });

  it('bringt geänderte Strecken in Entwurf, Angebot oder Auftrag', () => {
    const draft = [doc('angebot', { status: 'entwurf' })];
    expect(at({ documents: draft, quote: { ...quote, draft_id: 'angebot', action: 'sync', pending: 1 } })?.action?.label).toBe('Angebot aktualisieren');
    expect(at({ documents: [doc('angebot')], quote: { ...quote, action: 'new_offer', pending: 1 } })?.action?.label).toBe('Angebot bearbeiten');
    // Ohne Änderung bleibt es beim normalen Weg
    expect(at({ documents: [doc('angebot')], quote: { ...quote, action: 'new_offer' } })?.action?.kind).toBe('order');
  });

  it('Stornieren und neu: Bis der neue Auftrag fest ist, gilt keiner', () => {
    const old = doc('auftragsbestaetigung', { id: 'alt', number: 'AB-1', cancelled: true });
    const step = at({ documents: [doc('angebot'), old, doc('auftragsbestaetigung', { id: 'neu', number: null, status: 'entwurf' })], trip_order_list: [trip({ cancelled_at: '2027-01-01' })], quote: { ...quote, draft_id: 'neu' } });
    expect(step?.text).toContain('AB-1 ist storniert, es gibt noch keinen gültigen Auftrag.');
    expect(step?.action).toEqual(jasmine.objectContaining({ label: 'Auftragsbestätigung öffnen', link: ['/belege', 'neu'] }));
  });

  it('nennt beim Fahrtauftrag denselben Schritt wie die Fahrt selbst, die Taste sagt, wohin sie führt', () => {
    expect(at({ documents: ordered, trip_order_list: [trip()] })).toEqual(jasmine.objectContaining({ text: 'Fahrtauftrag: Bus fehlt.', action: jasmine.objectContaining({ label: 'Fahrtauftrag öffnen', link: ['/fahrtauftraege', 't'] }) }));
    expect(at({ documents: ordered, trip_order_list: [trip(), trip({ id: 'u', bus_no: 2 })] })?.text).toBe('Fahrtauftrag „Dresden“ (Bus 1): Bus fehlt. Danach ein weiterer.');
    const issue = trip({ status: 'disponiert', next_step: { step: 'ausgeben', label: 'An Fahrer ausgeben', text: 'Alles geplant' } });
    expect(at({ documents: ordered, trip_order_list: [issue] })).toEqual(jasmine.objectContaining({ text: 'Fahrtauftrag: Alles geplant. Geben Sie ihn an den Fahrer aus.', action: jasmine.objectContaining({ label: 'Fahrtauftrag öffnen' }) }));
    const back = trip({ status: 'ausgegeben', next_step: { step: 'erfassen', label: 'Rückerfassen', text: 'Die Fahrt ist vorbei' } });
    expect(at({ documents: ordered, trip_order_list: [back] })?.action?.link).toEqual(['/fahrtauftraege', 't', 'rueckerfassung']);
    const away = trip({ status: 'ausgegeben', next_step: { step: 'abwarten', label: null, text: 'Beim Fahrer' } });
    expect(at({ documents: ordered, trip_order_list: [away] })?.action).toBeUndefined();
    const from = (report_open: boolean) => trip({ status: 'ausgegeben', next_step: { step: 'abwarten', label: null, text: 'Beim Fahrer', report_from: '2027-01-01', report_open } });
    expect(at({ documents: ordered, trip_order_list: [from(false)] })?.text).toContain('Ab dem 01.01.2027');
    expect(at({ documents: ordered, trip_order_list: [from(false)] })?.action?.link).toEqual(['/fahrtauftraege', 't']);
    expect(at({ documents: ordered, trip_order_list: [from(true)] })?.action?.link).toEqual(['/fahrtauftraege', 't', 'rueckerfassung']);
    expect(at({ documents: [...ordered, doc('anzahlung', { payment_state: 'offen' })], trip_order_list: [away] })?.action?.link).toEqual(['/belege', 'anzahlung']);
  });

  it('Rechnung schon als Entwurf: Erst wird die Fahrt erfasst, dann festgeschrieben', () => {
    const documents = [...ordered, doc('rechnung', { status: 'entwurf' })];
    const away = trip({ status: 'ausgegeben', next_step: { step: 'abwarten', label: null, text: 'Beim Fahrer', report_from: '2027-01-30', report_open: false } });
    expect(at({ documents, trip_order_list: [away] })?.text).toContain('Ab dem 30.01.2027');
    expect(at({ documents, trip_order_list: [trip({ status: 'erledigt', next_step: null })] })?.action?.label).toBe('Rechnung öffnen');
  });

  it('nennt Widersprüche vor der Fahrt, danach zählt die Rückerfassung', () => {
    const missing = { kind: 'rueckfahrt_fehlt', section_id: 's', order_id: null, label: 'Rückfahrt', entered: '', planned: '' };
    const short = { kind: 'zu_knapp', section_id: 's', order_id: 't', label: 'Ankunft in Villach', entered: '25.12., 12:00', planned: '25.12., 15:05' };
    const step = (route_check: object[], trips = [trip()]) => at({ documents: ordered, trip_order_list: trips, route_check });
    expect(step([short, missing])?.action?.queryParams).toEqual({ journey: 'j', section: 's', return: '1' });
    expect(step([short])?.action?.link).toEqual(['/fahrtauftraege', 't']);
    expect(step([short])?.text).toContain('frühestens 25.12., 15:05 Uhr');
    expect(step([])?.action?.label).toBe('Fahrtauftrag öffnen');
    const back = trip({ status: 'ausgegeben', next_step: { step: 'erfassen', label: 'Rückerfassen', text: 'Die Fahrt ist vorbei' } });
    expect(step([missing], [back])?.action?.label).toBe('Rückerfassen');
  });

  it('führt nach der Rückerfassung zur Rechnung und zur Zahlung', () => {
    const done = [trip({ status: 'erledigt', next_step: { step: 'berechnen', label: 'Rechnung erstellen', text: '' } })];
    expect(at({ documents: ordered, trip_order_list: done })?.action).toEqual(jasmine.objectContaining({ kind: 'invoice', documentId: 'auftragsbestaetigung' }));
    expect(at({ documents: [...ordered, doc('rechnung', { payment_state: 'offen' })], trip_order_list: done })?.action?.fragment).toBe('zahlungen');
    expect(paymentStep(doc('rechnung', { payment_state: 'guthaben' }) as never, true).action?.label).toBe('Rückzahlung erfassen');
    expect(paymentStep(doc('rechnung', { payment_state: 'offen' }) as never, false).action).toBeUndefined();
    expect(paymentStep(doc('rechnung', { payment_state: 'bezahlt' }) as never, true).done).toBeTrue();
  });

  it('endet mit Zahlung, Ablehnung oder Absage', () => {
    expect(at({ state: 'abgesagt' })).toBeNull();
    expect(at({ state: 'abgeschlossen', documents: [doc('angebot')] })?.text).toContain('abgelehnt');
    expect(at({ state: 'abgeschlossen', documents: [doc('rechnung')] })?.text).toContain('bezahlt');
  });
});
