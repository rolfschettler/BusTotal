import { Process, ProcessDocument, ProcessTripOrder } from '../../core/process.service';
import { doneText, invoiceCell, nextStep, offerCell, orderCell, processLink, tripCell, waitText } from './process-row';

const all = { plan: true, book: true };
const today = '2027-03-15';
/** Beträge enthalten ein geschütztes Leerzeichen vor dem Euro-Zeichen. */
const plain = (text: string) => text.replace(/ /g, ' ');

function doc(over: Partial<ProcessDocument> = {}): ProcessDocument {
  return {
    id: 'd1', type: 'angebot', number: 'AN-1', status: 'festgeschrieben', cancelled: false, subject: null,
    document_date: '2027-01-05', gross_total: '100.00', payment: null, sent_at: '2027-01-05T10:00:00Z', ...over,
  };
}
function order(over: Partial<ProcessTripOrder> = {}): ProcessTripOrder {
  return {
    id: 't1', number: 'FA-1', status: 'entwurf', cancelled: false, date_from: '2027-05-01', date_to: '2027-05-01',
    vehicle: null, external_company: null, drivers: [], ...over,
  };
}
function process(over: Partial<Process> = {}): Process {
  return {
    id: 'p1', kind: 'journey', title: 'Dresden', state: 'laufend', date_from: null, date_to: null, customer: null, places: [], sections_count: 0,
    documents: [], trip_orders: [], attention: { todo: [], follow_up: []}, ...over,
  };
}

describe('Angebot und Kontakte in der Vorgangszeile', () => {
  const offer = (contact: ProcessDocument['contact']) => process({ documents: [doc({ contact })] });

  it('zeigt Zusage, Absage und den letzten Kontakt mit Wiedervorlage', () => {
    expect(offerCell(offer({ result: 'zugesagt', contacted_on: '2027-03-10', follow_up_on: null })).map((l) => l.text)).toContain('Kunde hat zugesagt (10.03.2027)');
    expect(offerCell(offer({ result: 'abgesagt', contacted_on: '2027-03-10', follow_up_on: null })).map((l) => l.text)).toContain('Kunde hat abgesagt (10.03.2027)');
    expect(offerCell(offer({ result: 'offen', contacted_on: '2027-03-10', follow_up_on: '2027-03-17' })).map((l) => l.text)).toContain('Kontakt 10.03.2027, nachfassen 17.03.2027');
  });
});

describe('Vorgangszeile', () => {
  it('zeigt leere Spalten als offen', () => {
    for (const cell of [offerCell, orderCell, tripCell, invoiceCell]) {
      expect(cell(process())[0].text).toBe('noch nicht erstellt');
      expect(cell(process({ state: 'abgesagt' }))[0].text).toBe('–');
    }
  });

  it('sagt, wenn ein Beleg übersprungen wurde und nicht mehr kommt', () => {
    const direct = process({ documents: [doc({ type: 'auftragsbestaetigung', number: 'AB-1' })] });
    expect(offerCell(direct)[0].text).toBe('ohne Angebot');
    expect(tripCell(direct)[0].text).toBe('noch nicht erstellt');
    const invoice = process({ kind: 'document', documents: [doc({ type: 'rechnung', number: 'RE-1' })] });
    expect([offerCell, orderCell, tripCell].map((cell) => cell(invoice)[0].text)).toEqual(['ohne Angebot', 'ohne Auftrag', 'ohne Fahrtauftrag']);
  });

  it('nennt jeden weiteren Beleg mit Nummer und Link', () => {
    const lines = offerCell(process({ documents: [doc({ id: 'a', number: 'AN-1' }), doc({ id: 'b', number: null, status: 'entwurf' })] }));
    expect(lines[0].text).toBe('Entwurf');
    expect(lines.at(-1)).toEqual(jasmine.objectContaining({ text: 'AN-1', link: ['/belege', 'a'] }));
  });

  it('zeigt den gültigen Beleg und nennt den stornierten', () => {
    const p = process({ documents: [doc({ id: 'a', number: 'AN-1', cancelled: true }), doc({ id: 'b', number: 'AN-2' })] });
    expect(offerCell(p).map((l) => plain(l.text))).toEqual(['AN-2', '05.01.2027 · 100,00 €', 'AN-1 storniert']);
  });

  it('fasst mehrere Fahrtaufträge zusammen', () => {
    const p = process({ trip_orders: [order({ id: 'a', status: 'disponiert', vehicle: 'HH-1', drivers: ['Meyer'] }), order({ id: 'b' })] });
    expect(tripCell(p).map((l) => l.text)).toEqual(['1 von 2 geplant', 'HH-1 · Meyer', 'FA-1 offen']);
  });

  it('markiert eine überfällige Rechnung', () => {
    const payment = { payable: '100.00', paid: '0.00', open: '100.00', state: 'offen' as const, overdue: true };
    const lines = invoiceCell(process({ documents: [doc({ type: 'rechnung', number: 'RE-1', payment })] }));
    expect(lines[0]).toEqual(jasmine.objectContaining({ text: 'RE-1 überfällig', tone: 'danger' }));
    expect(plain(lines[2].text)).toBe('offen 100,00 €');
  });

  it('führt vor dem ersten Beleg zur Strecke und zum Angebot', () => {
    expect(nextStep(process(), all, today)).toEqual({ text: 'Noch keine Fahrt eingetragen', label: 'Fahrt hinzufügen', link: ['/reisen', 'p1', 'fahrt'] });
    expect(nextStep(process({ sections_count: 2 }), all, today)).toEqual({ text: 'Fahrt geplant, Angebot fehlt noch', label: 'Angebot erstellen', link: ['/reisen', 'p1'] });
    expect(nextStep(process({ sections_count: 2 }), { plan: false, book: true }, today)).toBeNull();
  });

  it('führt vom Entwurf über die Disposition zur Rückerfassung', () => {
    expect(nextStep(process({ documents: [doc({ status: 'entwurf' })] }), all, today)).toEqual(jasmine.objectContaining({ text: 'Noch Entwurf: prüfen und festschreiben', label: 'Angebot öffnen' }));
    expect(nextStep(process({ documents: [doc()] }), all, today)).toEqual({ text: 'Wartet auf die Antwort des Kunden', label: 'Angebot öffnen', link: ['/belege', 'd1'] });
    expect(nextStep(process({ documents: [doc({ contact: { result: 'zugesagt', contacted_on: '2027-03-10', follow_up_on: null } })] }), all, today)?.label).toBe('Auftrag bestätigen');

    const confirmed = [doc(), doc({ id: 'ab', type: 'auftragsbestaetigung' })];
    expect(nextStep(process({ documents: confirmed, trip_orders: [order({ missing: ['Uhrzeiten', 'Bus', 'Fahrer'] })] }), all, today))
      .toEqual({ text: 'Noch einzutragen: Uhrzeiten, Bus, Fahrer', label: 'Fahrtauftrag öffnen', link: ['/fahrtauftraege', 't1'] });
    expect(nextStep(process({ documents: confirmed, trip_orders: [order(), order({ id: 't2' })] }), all, today)?.queryParams)
      .toEqual({ journey_id: 'p1' });
    expect(nextStep(process({ documents: confirmed, trip_orders: [order({ status: 'ausgegeben', date_to: '2027-03-01' })] }), all, today)?.label)
      .toBe('Fahrt rückerfassen');
  });

  it('nennt vor der Fahrt den Tag der Rückerfassung und öffnet sie ab dem ersten Fahrttag', () => {
    const documents = [doc({ id: 'ab', type: 'auftragsbestaetigung' })];
    const at = (over: Partial<ProcessTripOrder>, rights = all) => nextStep(process({ documents, trip_orders: [order({ status: 'ausgegeben', ...over })] }), rights, today);
    expect(at({})).toEqual({ text: 'Beim Fahrer, Rückerfassung ab 01.05.2027', label: 'Fahrtauftrag öffnen', link: ['/fahrtauftraege', 't1'] });
    const running = { date_from: today, date_to: '2027-03-17' };
    expect(at(running)?.link).toEqual(['/fahrtauftraege', 't1', 'rueckerfassung']);
    expect(at(running, { plan: false, book: true })?.label).toBe('Fahrt rückerfassen');
    expect(at(running, { plan: false, book: false })).toBeNull();
  });

  it('sagt dasselbe wie die Fahrtaufträge: umplanen und Fahrer informieren gehen dem Warten vor', () => {
    const documents = [doc({ type: 'auftragsbestaetigung' })];
    const at = (step: ProcessTripOrder['step'], rights = all) => nextStep(process({ documents, trip_orders: [order({ status: 'ausgegeben', step }), order({ id: 't2', status: 'ausgegeben', step: 'abwarten' })] }), rights, today);
    expect(at('umplanen')).toEqual({ text: 'Umplanen: doppelt verplant, abwesend oder gesperrt', label: 'Fahrtauftrag öffnen', link: ['/fahrtauftraege', 't1'] });
    expect(at('informieren')?.text).toBe('Nach dem Ausgeben geändert: neu drucken und Fahrer informieren');
    expect(at('umplanen', { plan: false, book: true })?.text).toContain('Beim Fahrer');
  });

  it('erinnert nach einer Absage an das Geld des Kunden und nennt das Guthaben', () => {
    const payment = { payable: '317.73', paid: '317.73', open: '0.00', credit: '0.00', state: 'bezahlt' as const, overdue: false, settled_by: null };
    const cancelled = (over = {}) => process({ state: 'abgesagt', documents: [doc({ id: 'az', type: 'anzahlung', payment: { ...payment, ...over } })] });
    const next = nextStep(cancelled(), all, today)!;
    expect([plain(next.text!), next.label, next.link, next.fragment]).toEqual(['Reise abgesagt, 317,73 € zurückzahlen', 'Rückzahlung erfassen', ['/belege', 'az'], 'zahlungen']);
    expect(nextStep(cancelled({ settled_by: { id: 'r', number: 'RE-9' } }), all, today)).toBeNull();
    expect(nextStep(cancelled({ paid: '0.00', state: 'offen' }), all, today)).toBeNull();
    const credit = process({ documents: [doc({ type: 'rechnung', payment: { ...payment, payable: '-357.00', paid: '0.00', credit: '357.00', state: 'guthaben' } })] });
    expect(plain(nextStep(credit, all, today)!.text!)).toBe('Guthaben: 357,00 € zurückzahlen');
  });

  it('bietet nichts an, was das Konto nicht darf, und nichts bei beendeten Vorgängen', () => {
    const none = { plan: false, book: false };
    expect(nextStep(process(), none, today)).toBeNull();
    expect(nextStep(process({ documents: [doc({ status: 'entwurf' })] }), none, today)?.label).toBe('Angebot öffnen');
    expect(nextStep(process({ state: 'abgesagt', documents: [doc()] }), all, today)).toBeNull();
  });

  it('führt bei einem Auftrag nach der Fahrt zur Rechnung, mit und ohne Reise', () => {
    const documents = [doc({ id: 'ab', type: 'auftragsbestaetigung' })];
    const chain = process({ kind: 'document', documents, date_from: '2027-03-01', date_to: '2027-03-02' });
    expect(nextStep(chain, all, today)).toEqual({ label: 'Rechnung erstellen', link: ['/belege', 'ab'] });
    expect(nextStep(process({ kind: 'document', documents, date_from: '2027-04-01', date_to: null }), all, today)).toBeNull();
    expect(nextStep(process({ documents, date_from: '2027-03-01' }), all, today)?.label).toBe('Rechnung erstellen');
  });

  it('Fahrt vorbei, aber nie ausgegeben: rückerfassen statt ausgeben', () => {
    const past = { status: 'disponiert' as const, vehicle: 'B-01', drivers: ['Bauer'], date_from: '2027-03-10', date_to: '2027-03-10' };
    const p = (over: object = {}) => process({ documents: [doc({ type: 'auftragsbestaetigung' })], trip_orders: [order({ id: 'a', ...past, ...over }), order({ id: 'b', ...past, ...over })] });
    expect(nextStep(p(), all, today)).toEqual({ text: 'Die Fahrt ist vorbei', label: 'Fahrt rückerfassen', link: ['/fahrtauftraege', 'a', 'rueckerfassung'] });
    expect(tripCell(p(), today)[0]).toEqual({ text: '0 von 2 rückerfasst', tone: 'todo' });
    // Am letzten Fahrttag lässt sich noch ausgeben, und ohne Bus und Fahrer ist zuerst die Einteilung dran
    expect(nextStep(p({ date_to: today }), all, today)).toEqual(jasmine.objectContaining({ text: 'Fertig geplant, noch nicht an den Fahrer ausgegeben', label: 'Fahrtaufträge öffnen' }));
    expect(nextStep(p({ status: 'entwurf', vehicle: null }), all, today)?.label).toBe('Fahrtaufträge öffnen');
  });

  it('nennt bei einem Guthaben die Rückzahlung und eine verrechnete Anzahlung', () => {
    const credit = { payable: '-50.00', paid: '0.00', open: '0.00', credit: '50.00', state: 'guthaben' as const, overdue: false };
    const invoice = process({ kind: 'document', documents: [doc({ type: 'rechnung', number: 'RE-2', payment: credit })] });
    expect(plain(invoiceCell(invoice)[2].text)).toBe('Guthaben 50,00 €');
    expect(nextStep(invoice, all, today)?.label).toBe('Rückzahlung erfassen');

    const settled = { payable: '100.00', paid: '40.00', open: '0.00', state: 'erledigt' as const, overdue: false };
    const both = [doc({ type: 'anzahlung', number: 'RE-1', payment: settled }), doc({ id: 'd2', type: 'rechnung', number: 'RE-2', payment: credit })];
    expect(invoiceCell(process({ documents: both })).map((l) => plain(l.text)).slice(-3)).toEqual(['RE-1', 'Anzahlung · 100,00 €', 'verrechnet']);
  });

  it('führt bei einer stornierten Rechnung mit Geld zuerst zur Rückzahlung', () => {
    const paid = (amount: string) => process({ kind: 'document', documents: [
      doc({ id: 'r1', type: 'rechnung', cancelled: true, payment: { payable: '100.00', paid: amount, open: '0.00', state: 'storniert', overdue: false } }),
      doc({ id: 'g1', type: 'gutschrift' }),
    ] });
    const next = nextStep(paid('100.00'), all, today)!;
    expect([plain(next.text!), next.label, next.link, next.fragment]).toEqual(['Rechnung storniert, 100,00 € zurückzahlen', 'Rückzahlung erfassen', ['/belege', 'r1'], 'zahlungen']);
    expect(nextStep(paid('0.00'), all, today)).toBeNull();
  });

  it('zeigt eine Anzahlung mit Nummer, Betrag und Zahlstand in der Spalte Rechnung', () => {
    const open = { payable: '100.00', paid: '0.00', open: '100.00', state: 'offen' as const, overdue: false };
    const advance = (over: Partial<ProcessDocument>) => process({ documents: [doc({ type: 'auftragsbestaetigung', number: 'AB-1' }), doc({ id: 'a1', type: 'anzahlung', number: 'RE-1', payment: open, ...over })] });
    const texts = (over: Partial<ProcessDocument> = {}) => invoiceCell(advance(over)).map((l) => plain(l.text));

    expect(texts()).toEqual(['RE-1', 'Anzahlung · 100,00 €', 'noch nicht bezahlt', 'Schlussrechnung noch nicht erstellt']);
    expect(invoiceCell(advance({}))[0].link).toEqual(['/belege', 'a1']);
    expect(orderCell(advance({})).map((l) => plain(l.text))).toEqual(['AB-1', '05.01.2027 · 100,00 €']);
    expect(texts({ payment: { ...open, state: 'bezahlt' } })[2]).toBe('bezahlt');
    expect(texts({ payment: { ...open, overdue: true } })[2]).toBe('überfällig');
    expect(texts({ number: null, status: 'entwurf', payment: null }).slice(0, 2)).toEqual(['Entwurf', 'Anzahlung · 100,00 €']);
  });

  it('Rechnung als Entwurf: Festschreiben erst, wenn die Fahrt erfasst ist', () => {
    const docs = [doc({ type: 'auftragsbestaetigung' }), doc({ id: 'r1', type: 'rechnung', number: null, status: 'entwurf' })];
    const at = (o: Partial<ProcessTripOrder>, rights = all) => nextStep(process({ documents: docs, trip_orders: [order(o)] }), rights, today);
    expect(at({ status: 'ausgegeben' })).toEqual(jasmine.objectContaining({ text: 'Beim Fahrer, Rückerfassung ab 01.05.2027', label: 'Fahrtauftrag öffnen' }));
    expect(at({ status: 'ausgegeben', date_from: '2027-03-10', date_to: '2027-03-10' })?.label).toBe('Fahrt rückerfassen');
    expect(at({ status: 'entwurf', missing: ['Bus'] })?.text).toBe('Noch einzutragen: Bus');
    expect(at({ status: 'entwurf' }, { plan: false, book: true })).toEqual(jasmine.objectContaining({ text: 'Die Rechnung wartet auf die Rückerfassung', label: 'Rechnung öffnen' }));
    expect(at({ status: 'erledigt' })?.label).toBe('Rechnung öffnen');
  });

  it('alles erledigt: sagt es und nennt den Tag, ab dem der Vorgang unter „Abgeschlossen“ steht', () => {
    const paid = doc({ type: 'rechnung', payment: { payable: '100.00', paid: '100.00', open: '0.00', state: 'bezahlt', overdue: false } });
    const p = (over: Partial<Process> = {}) => process({ date_from: '2027-03-14', date_to: today, documents: [paid], trip_orders: [order({ status: 'erledigt' })], ...over });
    expect(doneText(p(), today)).toBe('Alles erledigt. Ab morgen unter „Abgeschlossen“.');
    expect(doneText(p({ date_to: '2027-03-31' }), today)).toBe('Alles erledigt. Ab dem 01.04.2027 unter „Abgeschlossen“.');
    expect(doneText(p({ state: 'abgeschlossen' }), today)).toBe('Alles erledigt');
    // Hier fehlt noch etwas oder es ist nichts erledigt
    expect(doneText(p({ documents: [{ ...paid, payment: { ...paid.payment!, state: 'offen' } }] }), today)).toBeNull();
    expect(doneText(p({ documents: [paid, doc({ id: 'x', type: 'rechnung', status: 'entwurf' })] }), today)).toBeNull();
    expect(doneText(p({ trip_orders: [order({ status: 'ausgegeben' })] }), today)).toBeNull();
    expect(doneText(p({ state: 'abgesagt' }), today)).toBeNull();
    expect(doneText(process(), today)).toBeNull();
  });

  it('noch nicht verschickt: steht in der Spalte und geht der Zahlung vor', () => {
    const payment = { payable: '100.00', paid: '0.00', open: '100.00', state: 'offen' as const, overdue: false };
    const p = (type: 'rechnung' | 'anzahlung', over = {}) => process({ documents: [doc({ type, number: 'RE-1', payment, sent_at: null, ...over })] });
    for (const type of ['rechnung', 'anzahlung'] as const) {
      expect(invoiceCell(p(type)).map((l) => l.text)).toContain('noch nicht verschickt');
      expect(nextStep(p(type), { plan: true, book: false }, today)?.text).toBe('Noch nicht an den Kunden verschickt');
    }
    expect(nextStep(p('rechnung', { sent_at: '2027-03-01T10:00:00Z' }), all, today)?.label).toBe('Zahlung erfassen');
    // Schon bezahlt: Das fehlende Häkchen hält nichts mehr auf
    expect(invoiceCell(p('rechnung', { payment: { ...payment, state: 'bezahlt' } })).map((l) => l.text)).not.toContain('noch nicht verschickt');
  });

  it('offene Rechnung: sagt, dass der Kunde dran ist, mit dem Fälligkeitstag', () => {
    const payment = { payable: '100.00', paid: '0.00', open: '100.00', state: 'offen' as const, overdue: false };
    const invoice = doc({ type: 'rechnung', due_date: '2027-04-01', payment });
    expect(waitText(process({ documents: [invoice] }))).toBe('Wartet auf Zahlung, fällig am 01.04.2027');
    expect(waitText(process({ documents: [{ ...invoice, payment: { ...payment, state: 'teilweise' } }] }))).toContain('Wartet auf Zahlung');
    expect(waitText(process({ documents: [{ ...invoice, payment: { ...payment, state: 'bezahlt' } }] }))).toBeNull();
    expect(waitText(process({ documents: [{ ...invoice, cancelled: true }] }))).toBeNull();
    expect(waitText(process())).toBeNull();
  });

  it('öffnet die Reise, ohne Reise den neuesten gültigen Beleg', () => {
    expect(processLink(process())).toEqual(['/reisen', 'p1']);
    const chain = process({ kind: 'document', documents: [doc({ id: 'a' }), doc({ id: 'b' }), doc({ id: 'c', cancelled: true })] });
    expect(processLink(chain)).toEqual(['/belege', 'b']);
  });
});
