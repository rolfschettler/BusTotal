import { Process, ProcessDocument, ProcessTripOrder } from '../../core/process.service';
import { invoiceCell, nextStep, offerCell, orderCell, processLink, tripCell } from './process-row';

const all = { plan: true, book: true };
const today = '2027-03-15';
/** Beträge enthalten ein geschütztes Leerzeichen vor dem Euro-Zeichen. */
const plain = (text: string) => text.replace(/ /g, ' ');

function doc(over: Partial<ProcessDocument> = {}): ProcessDocument {
  return {
    id: 'd1', type: 'angebot', number: 'AN-1', status: 'festgeschrieben', cancelled: false, subject: null,
    document_date: '2027-01-05', gross_total: '100.00', payment: null, ...over,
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
    id: 'p1', kind: 'journey', title: 'Dresden', state: 'laufend', date_from: null, date_to: null, customer: null, places: [],
    documents: [], trip_orders: [], attention: { todo: [], follow_up: [], rejected: false }, ...over,
  };
}

describe('Angebot und Kontakte in der Vorgangszeile', () => {
  const offer = (contact: ProcessDocument['contact']) => process({ documents: [doc({ contact })] });

  it('zeigt Zusage, Absage und den letzten Kontakt mit Wiedervorlage', () => {
    expect(offerCell(offer({ result: 'zugesagt', contacted_on: '2027-03-10', follow_up_on: null })).map((l) => l.text)).toContain('Kunde hat zugesagt (10.03.2027)');
    expect(offerCell(offer({ result: 'abgesagt', contacted_on: '2027-03-10', follow_up_on: null })).map((l) => l.text)).toContain('Kunde hat abgesagt (10.03.2027)');
    expect(offerCell(offer({ result: 'offen', contacted_on: '2027-03-10', follow_up_on: '2027-03-17' })).map((l) => l.text)).toContain('Kontakt 10.03.2027, nachfassen 17.03.2027');
  });

  it('bietet bei abgelehntem Angebot keinen nächsten Schritt an', () => {
    const p = process({ documents: [doc()], attention: { todo: [], follow_up: [], rejected: true } });
    expect(nextStep(p, all, today)).toBeNull();
  });
});

describe('Vorgangszeile', () => {
  it('zeigt leere Spalten als offen', () => {
    for (const cell of [offerCell, orderCell, tripCell, invoiceCell]) {
      expect(cell(process())[0].text).toBe('noch offen');
    }
  });

  it('zeigt den gültigen Beleg und nennt den stornierten', () => {
    const p = process({ documents: [doc({ id: 'a', number: 'AN-1', cancelled: true }), doc({ id: 'b', number: 'AN-2' })] });
    expect(offerCell(p).map((l) => plain(l.text))).toEqual(['AN-2', '05.01.2027 · 100,00 €', 'AN-1 storniert']);
  });

  it('fasst mehrere Fahrtaufträge zusammen', () => {
    const p = process({ trip_orders: [order({ id: 'a', status: 'disponiert', vehicle: 'HH-1', drivers: ['Meyer'] }), order({ id: 'b' })] });
    expect(tripCell(p).map((l) => l.text)).toEqual(['1 von 2 eingeteilt', 'HH-1 · Meyer', 'FA-1 offen']);
  });

  it('markiert eine überfällige Rechnung', () => {
    const payment = { payable: '100.00', paid: '0.00', open: '100.00', state: 'offen' as const, overdue: true };
    const lines = invoiceCell(process({ documents: [doc({ type: 'rechnung', number: 'RE-1', payment })] }));
    expect(lines[0]).toEqual(jasmine.objectContaining({ text: 'RE-1 überfällig', tone: 'danger' }));
    expect(plain(lines[2].text)).toBe('offen 100,00 €');
  });

  it('führt vom Entwurf über die Disposition zur Rückerfassung', () => {
    expect(nextStep(process({ documents: [doc({ status: 'entwurf' })] }), all, today)?.label).toBe('Angebot festschreiben');
    expect(nextStep(process({ documents: [doc()] }), all, today)?.label).toBe('Auftrag bestätigen');

    const confirmed = [doc(), doc({ id: 'ab', type: 'auftragsbestaetigung' })];
    expect(nextStep(process({ documents: confirmed, trip_orders: [order()] }), all, today))
      .toEqual({ label: 'Fahrer/Fahrzeug disponieren', link: ['/fahrtauftraege', 't1'] });
    expect(nextStep(process({ documents: confirmed, trip_orders: [order(), order({ id: 't2' })] }), all, today)?.queryParams)
      .toEqual({ journey_id: 'p1' });
    expect(nextStep(process({ documents: confirmed, trip_orders: [order({ status: 'ausgegeben', date_to: '2027-03-01' })] }), all, today)?.label)
      .toBe('Fahrt zurückerfassen');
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

  it('nennt bei einem Guthaben die Rückzahlung und eine verrechnete Anzahlung', () => {
    const credit = { payable: '-50.00', paid: '0.00', open: '0.00', credit: '50.00', state: 'guthaben' as const, overdue: false };
    const invoice = process({ kind: 'document', documents: [doc({ type: 'rechnung', number: 'RE-2', payment: credit })] });
    expect(plain(invoiceCell(invoice)[2].text)).toBe('Guthaben 50,00 €');
    expect(nextStep(invoice, all, today)?.label).toBe('Rückzahlung erfassen');

    const settled = { payable: '100.00', paid: '40.00', open: '0.00', state: 'erledigt' as const, overdue: false };
    expect(orderCell(process({ documents: [doc({ type: 'anzahlung', number: 'RE-1', payment: settled })] })).at(-1))
      .toEqual(jasmine.objectContaining({ text: 'Anzahlung verrechnet', tone: 'done' }));
  });

  it('öffnet die Reise, ohne Reise den neuesten gültigen Beleg', () => {
    expect(processLink(process())).toEqual(['/reisen', 'p1']);
    const chain = process({ kind: 'document', documents: [doc({ id: 'a' }), doc({ id: 'b' }), doc({ id: 'c', cancelled: true })] });
    expect(processLink(chain)).toEqual(['/belege', 'b']);
  });
});
