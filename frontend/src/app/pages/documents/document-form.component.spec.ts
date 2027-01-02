import { TestBed } from '@angular/core/testing';
import { ConfirmService } from '../../core/confirm.service';
import { BusDocument } from '../../core/document.service';
import { MailModalComponent } from '../../shared/mail-modal.component';
import { Page } from '../../testing/page';
import { DocumentFormComponent } from './document-form.component';

const line = (title: string, over: object = {}) => ({ title, description: null, quantity: '1.000', unit: 'Fahrt', trip_kind: null, unit_price: '100.00', tax_rate: '19.00', tax_note: null, ...over });
const doc = (over: object = {}): BusDocument => ({
  id: 'd1', type: 'angebot', status: 'entwurf', number: null, customer_id: 'c1', customer: { id: 'c1', display_name: 'Gymnasium', customer_number: 'K-1' }, subject: 'Villach',
  intro_text: null, footer_text: null, notes: null, document_date: '2027-01-02', service_date_from: '2027-05-10', service_date_to: '2027-05-12', payment_term_days: 14, price_mode: 'fest',
  lines: [line('Busfahrt'), line('Maut')], by_hand: { pickup_place: null, destination: null }, journey: null, deductions: null, existing_followups: {}, ...over,
}) as unknown as BusDocument;
const lists = {
  '/api/documents/types': [{ value: 'angebot', label: 'Angebot', invoice: false, convertible_to: [] }, { value: 'rechnung', label: 'Rechnung', invoice: true, convertible_to: [] }],
  '/api/tax-rates': [{ id: 't1', name: 'Regelsatz', rate: '19.00', active: true }, { id: 't2', name: 'Steuerfrei', rate: '0.00', active: true }],
};
const open = (d = doc()) => Page.open(DocumentFormComponent, { id: 'd1', answers: { ...lists, '/api/documents/d1': d } });
const create = () => Page.open(DocumentFormComponent, { answers: lists });

describe('Beleg bedienen', () => {
  it('festgeschrieben: schon vor dem Senden steht da, in welcher Form der Kunde den Beleg bekommt', async () => {
    const p = await open(doc({ type: 'rechnung', status: 'festgeschrieben', number: 'RE-1', mail_format: { label: 'ZUGFeRD', note: 'Eine Datei.' } }));
    expect(p.text()).toContain('Per E-Mail geht hinaus: ZUGFeRD');
  });

  it('der Kunde steht im Kopf und führt zum Kunden, auch beim festgeschriebenen Beleg', async () => {
    const p = await open(doc({ status: 'festgeschrieben', number: 'AN-1' }));
    const line = p.root.querySelector('.form-head app-customer-line')!;
    expect(line.textContent).toContain('Kunde: Gymnasium');
    expect(line.querySelector('a')!.getAttribute('href')).toBe('/kunden/c1');
  });

  it('Fahrt mit Festpreis: Umfang, Fahrzeugtyp und Busse sind im Entwurf änderbar, die Preisart nicht', async () => {
    const p = await open(doc({ fixed_price: true, by_hand: { pickup_place: 'Schulhof', destination: 'Ulm', one_way: false, abroad: false, vehicle_type: 'reisebus', vehicle_type_label: 'Reisebus', buses: 1 } }));
    expect(p.root.querySelector('#price_mode')).toBeNull();
    await p.type('#buses', '3');
    p.root.querySelector<HTMLInputElement>('#abroad')!.click();
    await p.click('Speichern');
    const sent = p.http.expectOne((r) => r.method === 'PUT').request.body;
    expect([sent.buses, sent.abroad, sent.one_way]).toEqual([3, true, false]);
  });

  it('Monatsrechnung: fester Preis je Fahrt, keine Wahl der Preisart', async () => {
    const p = await open(doc({ type: 'rechnung', regular_trips: 2 }));
    expect(p.root.querySelector('#title0')).not.toBeNull();
    expect(p.root.querySelector('#price_mode')).toBeNull();
  });

  it('neue Rechnung leer gespeichert: Pflichtfelder rot, Sprung zum ersten, nichts geht hinaus', async () => {
    const p = await create();
    expect(p.red()).toEqual([]);
    await p.click('Beleg anlegen');
    expect(p.red()).toEqual(['customerSearch', 'service_date_from', 'title0']);
    expect(p.jumps()).toEqual(['customerSearch']);
    p.http.expectNone((r) => r.method === 'POST');
  });

  it('noch einmal gespeichert: springt wieder zum ersten Fehler, auch mit Strg+S', async () => {
    const p = await create();
    await p.click('Beleg anlegen');
    p.jumps();
    await p.saveKey();
    expect(p.jumps()).toEqual(['customerSearch']);
  });

  it('Fehler beheben: Die Seite springt nicht', async () => {
    const p = await create();
    await p.click('Beleg anlegen');
    p.jumps();
    await p.type('#service_date_from', '2027-05-10');
    await p.type('#title0', 'Busfahrt');
    expect(p.red()).toEqual(['customerSearch']);
    expect(p.jumps()).toEqual([]);
  });

  it('Kunde suchen und wählen, dann speichern', async () => {
    const p = await create();
    await p.type('#customerSearch', 'Gym');
    await p.settle(120);
    await p.answer('GET', '/api/customers', { data: [{ id: 'c1', display_name: 'Gymnasium', customer_number: 'K-1', company_name: 'Gymnasium' }], total: 1 });
    p.root.querySelector<HTMLButtonElement>('.list-group-item')!.click();
    await p.settle();
    expect(p.field('#customerSearch').value).toBe('Gymnasium (K-1)');
    await p.type('#service_date_from', '2027-05-10');
    await p.type('#title0', 'Busfahrt');
    await p.type('#price0', '1200');
    await p.click('Beleg anlegen');
    const sent = await p.answer('POST', '/api/documents', doc());
    expect(sent).toEqual(jasmine.objectContaining({ type: 'rechnung', customer_id: 'c1', service_date_from: '2027-05-10' }));
    expect(sent.lines[0]).toEqual(jasmine.objectContaining({ title: 'Busfahrt', unit_price: 1200, tax_rate: 19 }));
  });

  it('Rechnung ohne Fahrt: nur „Leistung am“, das Ende ist derselbe Tag', async () => {
    const p = await open(doc({ type: 'rechnung', by_hand: null, service_date_to: null }));
    expect(p.text()).toContain('Leistung am');
    for (const word of ['Abreise', 'Rückkehr', 'Tagesfahrt']) expect(p.text()).not.toContain(word);
    expect(p.root.querySelector('#service_date_to')).toBeNull();
    await p.type('#service_date_from', '');
    await p.click('Speichern');
    expect(p.red()).toEqual(['service_date_from']);
    expect(p.text()).toContain('Bitte angeben, wann die Leistung war.');
    await p.type('#service_date_from', '2027-05-20');
    await p.click('Speichern');
    const sent = await p.answer('PUT', '/api/documents/d1', doc({ type: 'rechnung', by_hand: null }));
    expect(sent).toEqual(jasmine.objectContaining({ service_date_from: '2027-05-20', service_date_to: '2027-05-20' }));
  });

  it('Monatsrechnung behält „Leistung von“ und „Leistung bis“', async () => {
    const p = await open(doc({ type: 'rechnung', by_hand: null, regular_trips: 3 }));
    expect(p.text()).toContain('Leistung von');
    expect(p.field('#service_date_to').value).toBe('2027-05-12');
  });

  it('Angebot: Die Rückkehr folgt einer späteren Abreise', async () => {
    const p = await open();
    await p.type('#service_date_from', '2027-05-20');
    expect(p.field('#service_date_to').value).toBe('2027-05-20');
  });

  it('Angebot ohne Preis: führt zum Preis und bietet Festschreiben nicht an', async () => {
    const p = await open(doc({ lines: [line('Fahrt nach Ulm', { unit_price: '0.00' })], journey: {
      id: 'j1', title: 'Fahrt nach Ulm', state: 'geplant', date_from: null, date_to: null, sections: [{ id: 's1', vehicles: [] }], trip_order_list: [], trip_orders: null,
      documents: [{ id: 'd1', type: 'angebot', number: null, status: 'entwurf', cancelled: false, replaced: false, gross_total: '0.00', payment_state: null }],
      quote: { draft_id: 'd1', draft_type: 'angebot', issued_id: null, issued_type: null, sections: [], action: 'open', pending: 0, blocked: null },
    } }));
    expect(p.buttons('.next-step')).toEqual(['Preis eintragen']);
    expect(p.buttons('.head-actions')).not.toContain('Festschreiben');
    await p.click('Preis eintragen');
    expect(p.jumps()).toEqual(['price0']);
  });

  it('Festschreiben ohne Rückkehr: Das Feld wird rot, ohne Rückfrage und ohne Anfrage', async () => {
    const p = await open(doc({ service_date_to: null }));
    await p.click('Festschreiben');
    expect(p.red()).toEqual(['service_date_to']);
    expect(p.jumps()).toEqual(['service_date_to']);
    expect(p.text()).toContain('Bitte das Rückkehrdatum angeben.');
  });

  describe('Rechnung mit offener Fahrt', () => {
    const invoice = (report_from: string | null) => doc({ type: 'rechnung', journey: { id: 'j1', title: 'Berlin', state: 'geplant', date_from: null, date_to: null, sections: [], trip_order_list: [], trip_orders: null, documents: [] },
      trip_check: { suggestions: [], hints: [], open_orders: [{ id: 't1', number: 'FA-1', title: 'Berlin', bus_no: 1, status: 'ausgegeben', date_from: '2027-01-30', report_from }] } });

    it('vor der Fahrt: nennt den Tag statt der Taste „Fahrt rückerfassen“', async () => {
      const p = await open(invoice('2027-01-30'));
      expect(p.text()).toContain('Die Fahrt ist erst am 30.01.2027.');
      expect(p.text()).not.toContain('Fahrt rückerfassen');
    });

    it('ab dem ersten Fahrttag: die Taste ist da', async () => {
      const p = await open(invoice(null));
      expect(p.buttons('.next-step')).toEqual(['Fahrt rückerfassen']);
      expect(p.buttons('.head-actions')).toContain('Festschreiben');
    });

    it('Festschreiben ohne Rückerfassung: sagt, was fehlt, und schreibt nur auf ausdrücklichen Wunsch fest', async () => {
      const p = await open(invoice(null));
      const choose = spyOn(TestBed.inject(ConfirmService), 'choose').and.resolveTo(null);
      await p.click('Festschreiben');
      expect(choose.calls.mostRecent().args[0].message).toContain('können in dieser Rechnung nicht berücksichtigt werden');
      p.http.expectNone('/api/documents/d1/finalize');

      choose.and.resolveTo('alt');
      await p.click('Festschreiben');
      const sent = p.http.expectOne('/api/documents/d1/finalize');
      expect(sent.request.body.without_trip_values).toBeTrue();
      // Eine Rückfrage genügt
      expect(p.ask).not.toHaveBeenCalled();
    });

    it('Fahrt ins Ausland: ohne Rückerfassung geht es nur zur Rückerfassung, nicht zum Festschreiben', async () => {
      const base = invoice(null);
      const p = await open({ ...base, trip_check: { ...base.trip_check!, required: true } });
      const choose = spyOn(TestBed.inject(ConfirmService), 'choose');
      p.ask.and.resolveTo(false);
      await p.click('Festschreiben');
      expect(choose).not.toHaveBeenCalled();
      expect(p.ask.calls.mostRecent().args[0].message).toContain('Auslandsanteil');
      p.http.expectNone('/api/documents/d1/finalize');
    });

    it('Fahrt nach Strecke: Preisart steht fest, ohne gefahrene Kilometer kein Festschreiben', async () => {
      const base = invoice(null);
      const p = await open({ ...base, by_route: true, price_mode: 'km', trip_check: { ...base.trip_check!, required: true, by_route: true } } as never);
      expect(p.root.querySelector('#price_mode')).toBeNull();
      expect(p.text()).toContain('Nach gefahrenen Kilometern');
      expect(p.text()).not.toContain('Strecken und Busse ändern Sie');
      p.ask.and.resolveTo(false);
      await p.click('Festschreiben');
      expect(p.ask.calls.mostRecent().args[0].message).toContain('gefahrenen Kilometern');
      p.http.expectNone('/api/documents/d1/finalize');
    });

    it('gelöschte Leistung: kein Kasten, erst das Festschreiben fragt nach und kann sie zurückholen', async () => {
      const line = (ref: string, net: string | null) => ({ ref, kind: 'extra', title: ref, detail: '', net, takeable: true, note: null });
      const base = invoice(null);
      const withLines = (suggestions: unknown[]) => ({ ...base, trip_check: { open_orders: [], hints: [], suggestions } });
      const p = await open(withLines([line('Sonderfahrt', '100.00'), line('Parken', '20.00')]) as never);
      expect(p.text()).not.toContain('Aus der Fahrt');
      expect(p.text()).not.toContain('Sonderfahrt');
      const choose = spyOn(TestBed.inject(ConfirmService), 'choose').and.resolveTo('main');
      await p.click('Festschreiben');
      expect(choose.calls.mostRecent().args[0].message).toMatch(/• Sonderfahrt, 100,00/);
      expect(await p.answer('POST', '/api/documents/d1/trip-lines', withLines([line('Parken', '20.00')]))).toEqual({ ref: 'Sonderfahrt' });
      expect(await p.answer('POST', '/api/documents/d1/trip-lines', withLines([]))).toEqual({ ref: 'Parken' });
      expect(p.text()).toContain('Prüfen Sie die Positionen und den neuen Betrag');
      expect(p.buttons('.next-step')).toEqual(['Festschreiben']);
      await p.click('Festschreiben');
      expect(p.http.expectOne('/api/documents/d1/finalize').request.body.without_trip_values).toBeFalse();
    });

    it('Hinweise zur Steuer stehen als „Bitte prüfen“ da', async () => {
      const p = await open({ ...invoice(null), trip_check: { open_orders: [], hints: ['Reisevorleistung klären.'], suggestions: [] } } as never);
      expect(p.text()).toContain('Bitte prüfen');
      expect(p.text()).toContain('Reisevorleistung klären.');
    });
  });

  it('Rückkehr vor der Abreise: rot mit Grund', async () => {
    const p = await open();
    await p.type('#service_date_to', '2027-05-01');
    await p.click('Speichern');
    expect(p.red()).toEqual(['service_date_to']);
    expect(p.text()).toContain('Die Rückkehr liegt vor der Abreise.');
  });

  it('Fehler des Servers an der zweiten Position: bleibt dort, wenn die erste entfernt wird', async () => {
    const p = await open();
    await p.type('#price1', '5');
    await p.saveKey();
    await p.answer('PUT', '/api/documents/d1', { message: 'Fehler', errors: { 'lines.1.unit_price': ['Der Preis ist zu niedrig.'] } }, 422);
    expect(p.red()).toEqual(['price1']);
    await p.click('Position 1 entfernen');
    expect(p.field('#title0').value).toBe('Maut');
    expect(p.red()).toEqual(['price0']);
  });

  it('Fehler in den zugeklappten Details: Die Position klappt auf', async () => {
    const p = await open();
    await p.type('#price1', '5');
    await p.saveKey();
    await p.answer('PUT', '/api/documents/d1', { message: 'Fehler', errors: { 'lines.1.tax_note': ['Bitte den Grund angeben.'] } }, 422);
    expect(p.red()).toEqual(['note1']);
  });

  it('Verwerfen stellt den gespeicherten Stand her', async () => {
    const p = await open();
    await p.type('#subject', 'anders');
    await p.click('Verwerfen');
    expect(p.field('#subject').value).toBe('Villach');
  });

  it('E-Rechnung nachträglich erstellen: kommt nicht auf den PC, danach geht sie per E-Mail mit und lässt sich herunterladen', async () => {
    const save = spyOn(HTMLAnchorElement.prototype, 'click');
    const issued = { type: 'rechnung' as const, status: 'festgeschrieben' as const, number: 'RE-1', net_total: '100.00', tax_total: '19.00', gross_total: '119.00' };
    const p = await open(doc({ ...issued, mail_format: { label: 'PDF', note: null } }));
    expect(p.text()).toContain('war sie beim Kunden nicht eingestellt');
    await p.click('E-Rechnung erstellen');
    expect(p.text()).toContain('Wird erstellt …');
    await p.answer('POST', '/api/documents/d1/einvoice', doc({ ...issued, einvoice_format: 'xrechnung', mail_format: { label: 'ZUGFeRD', note: null } }));
    expect(save).not.toHaveBeenCalled();
    expect(p.text()).toContain('Per E-Mail geht hinaus: ZUGFeRD');
    expect(p.text()).not.toContain('E-Rechnung erstellen');

    await p.click('XML herunterladen');
    await p.answer('GET', '/api/documents/d1/einvoice', new Blob(['<xml/>']));
    expect(save).toHaveBeenCalledTimes(1);
    expect(p.text()).toContain('RE-1.xml wurde heruntergeladen.');
  });

  it('PDF herunterladen: normaler Download, nie eine Frage nach einem Ordner', async () => {
    const save = spyOn(HTMLAnchorElement.prototype, 'click');
    const ask = spyOn(FileSystemHandle.prototype as unknown as { requestPermission(): Promise<string> }, 'requestPermission');
    const p = await open(doc({ type: 'rechnung', status: 'festgeschrieben', number: 'RE-1' }));
    await p.click('PDF herunterladen');
    await p.answer('GET', '/api/documents/d1/pdf', new Blob(['%PDF']));
    expect(save).toHaveBeenCalledTimes(1);
    expect(ask).not.toHaveBeenCalled();
    expect(p.text()).toContain('RE-1.pdf wurde heruntergeladen.');
  });

  it('Rechnung festschreiben: sagt vorher und nachher, dass PDF und E-Rechnung von selbst entstehen', async () => {
    const base = { type: 'rechnung' as const, customer: { id: 'k', display_name: 'Schule', customer_number: 'K-1', einvoice: true } };
    const p = await open(doc(base as never));
    await p.click('Festschreiben');
    expect(p.ask.calls.mostRecent().args[0].message).toContain('PDF und E-Rechnung werden dabei von selbst erstellt');
    await p.answer('POST', '/api/documents/d1/finalize', doc({ ...base, status: 'festgeschrieben', number: 'RE-1', einvoice_format: 'xrechnung' } as never));
    expect(p.text()).toContain('Festgeschrieben als RE-1. PDF und E-Rechnung sind erstellt und gespeichert.');
    expect(p.text()).toContain('XML herunterladen');
    expect(p.text()).not.toContain('E-Rechnung erstellen');
  });

  it('Häkchen „An den Kunden verschickt“: speichert sofort, danach stehen Datum und Name da; ein Fehler nimmt es zurück', async () => {
    const base = { type: 'rechnung' as const, status: 'festgeschrieben' as const, number: 'RE-1', payment: { payable: '119.00', paid: '0.00', open: '119.00', state: 'offen' as const, overdue: false } };
    const p = await open(doc(base as never));
    expect(p.text()).toContain('Schicken Sie die Rechnung dem Kunden');
    expect(p.buttons('.next-step')).toEqual(['Per E-Mail senden …']);
    const box = () => p.field('#sent') as unknown as HTMLInputElement;
    expect(box().checked).toBeFalse();
    box().click();
    await p.answer('PUT', '/api/documents/d1/sent', doc({ ...base, sent_at: '2027-01-05T10:00:00Z', sent_by_name: 'Rolf' } as never));
    expect(box().checked).toBeTrue();
    expect(p.text()).toContain('am 05.01.2027');
    expect(p.text()).toContain('eingetragen von Rolf');
    expect(p.text()).not.toContain('Schicken Sie die Rechnung dem Kunden');
    box().click();
    await p.answer('PUT', '/api/documents/d1/sent', { message: 'x' }, 500);
    expect(box().checked).toBeTrue();
  });

  it('Angebot: senden oben rechts, danach stehen Verlauf und Datum da', async () => {
    const base = { status: 'festgeschrieben' as const, number: 'AN-1' };
    const p = await open(doc(base));
    expect(p.buttons('.head-actions')).toContain('Per E-Mail senden …');
    const ask = spyOn(MailModalComponent, 'ask').and.resolveTo({ mails: [], text: 'E-Mail verschickt an a@b.de.' });
    await p.click('Per E-Mail senden');
    expect(ask.calls.mostRecent().args.slice(1)).toEqual([{ kind: 'documents', id: 'd1' }, 'Angebot AN-1']);
    await p.answer('GET', '/api/documents/d1', doc({ ...base, sent_at: '2027-01-05T10:00:00Z', mails: [{ id: 'm', at: '2027-01-05T10:00:00Z', to: ['a@b.de'], subject: '', state: 'gesendet', mode: 'live', error: null, by: 'Rolf' }] }));
    expect(p.text()).toContain('E-Mail verschickt an a@b.de.');
    expect(p.text()).toContain('05.01.2027');
  });

  for (const [name, over] of Object.entries({ Entwurf: {}, 'ersetztes Angebot': { status: 'festgeschrieben', number: 'AN-1', replaced_by: { id: 'x', number: null } } })) {
    it(`${name}: lässt sich nicht verschicken`, async () => {
      const p = await open(doc(over));
      expect(p.buttons('.head-actions')).not.toContain('Per E-Mail senden …');
    });
  }

  it('E-Rechnung geht nicht: Die Anzeige verschwindet, der Grund steht da', async () => {
    const p = await open(doc({ type: 'rechnung', status: 'festgeschrieben', einvoice_format: 'xrechnung', number: 'RE-1', net_total: '100.00', tax_total: '19.00', gross_total: '119.00' }));
    await p.click('PDF herunterladen');
    await p.settle(20);
    const errors = { document: ['E-Rechnung: Beim Kunden fehlt das Land.'] };
    await p.answer('GET', '/api/documents/d1/zugferd', new Blob([JSON.stringify({ message: 'x', errors })]), 422);
    await p.settle(20);
    expect(p.text()).toContain('Beim Kunden fehlt das Land.');
    expect(p.text()).not.toContain('Wird geholt …');
    expect(p.text()).not.toContain('heruntergeladen');
  });

  // Tasten haben zwei Plätze: der nächste Schritt im Kasten, alles andere oben rechts
  const trip = (over = {}) => ({ id: 't', title: 'Villach', bus_no: 1, status: 'erledigt', cancelled_at: null, next_step: null, ...over });
  const order = (trips: object[]) => doc({
    id: 'd1', type: 'auftragsbestaetigung', status: 'festgeschrieben', number: 'AB-1', gross_total: '100.00', net_total: '84.03', tax_total: '15.97',
    journey: {
      id: 'j1', title: 'Villach', state: 'laufend', date_from: null, date_to: null, sections: [{ id: 's1', vehicles: [] }], trip_order_list: trips, trip_orders: null,
      documents: [{ id: 'd1', type: 'auftragsbestaetigung', number: 'AB-1', status: 'festgeschrieben', cancelled: false, replaced: false, gross_total: '100.00', payment_state: null }],
      quote: { draft_id: null, draft_type: null, issued_id: 'd1', issued_type: 'auftragsbestaetigung', sections: [], action: trips.some((t) => (t as { status: string }).status === 'erledigt') ? null : 'restart', pending: 0, locked: null },
    },
  });
  const openOrder = (trips: object[]) => Page.open(DocumentFormComponent, { id: 'd1', answers: {
    ...lists, '/api/documents/types': [{ value: 'auftragsbestaetigung', label: 'Auftragsbestätigung', invoice: false, convertible_to: ['anzahlung', 'rechnung'] },
      { value: 'anzahlung', label: 'Anzahlungsrechnung', invoice: true, convertible_to: [] }, { value: 'rechnung', label: 'Rechnung', invoice: true, convertible_to: [] }], '/api/documents/d1': order(trips),
  } });

  it('Auftrag vor der Fahrt: Anzahlung möglich, Drucken oben rechts', async () => {
    const p = await openOrder([trip({ status: 'entwurf', next_step: { step: 'einteilen', label: 'Disponieren', text: 'Bus fehlt' } })]);
    expect(p.buttons('.next-step')).toEqual(['Fahrtauftrag öffnen']);
    expect(p.buttons('.head-actions')).toEqual(['Stornieren und neu', 'Anzahlungsrechnung erstellen', 'Rechnung erstellen', 'Per E-Mail senden …', 'Drucken']);
  });

  it('Auftrag nach der Rückerfassung: Rechnung im Kasten, keine Anzahlung mehr', async () => {
    const p = await openOrder([trip()]);
    expect(p.buttons('.next-step')).toEqual(['Rechnung erstellen']);
    expect(p.buttons('.head-actions')).toEqual(['Per E-Mail senden …', 'Drucken']);
    expect(p.root.querySelectorAll('.form-head app-help-link').length).toBe(1);
  });

  it('Auftrag storniert und neu: Grund und Nachfolger stehen oben, Folgebelege gibt es nicht mehr', async () => {
    const d = { ...order([]), cancel_reason: 'Ein Bus mehr', replaced_by: { id: 'd2', number: null } } as unknown as { journey: { documents: object[]; quote: object } };
    d.journey.documents = [{ ...d.journey.documents[0], cancelled: true }, { ...d.journey.documents[0], id: 'd2', number: null, status: 'entwurf' }];
    d.journey.quote = { ...d.journey.quote, draft_id: 'd2', draft_type: 'auftragsbestaetigung', issued_id: null, issued_type: null, action: null };
    const p = await Page.open(DocumentFormComponent, { id: 'd1', answers: { ...lists,
      '/api/documents/types': [{ value: 'auftragsbestaetigung', label: 'Auftragsbestätigung', invoice: false, convertible_to: ['anzahlung', 'rechnung'] }], '/api/documents/d1': d } });
    expect(p.root.querySelector('.form-head .flag')!.textContent).toBe('Storniert');
    expect(p.text()).toContain('Storniert, Grund: Ein Bus mehr. Ersetzt durch den neuen Entwurf.');
    expect(p.buttons('.next-step')).toEqual(['Auftragsbestätigung öffnen']);
    expect(p.buttons('.head-actions')).toEqual(['Drucken']);
  });

  it('Entwurf ohne Reise: kein Kasten, Festschreiben ist oben rechts die gefüllte Taste, bis etwas zu speichern ist', async () => {
    const p = await open();
    expect(p.buttons('.head-actions')).toEqual(['Drucken', 'Festschreiben']);
    const filled = () => p.root.querySelectorAll('.head-actions .btn-primary').length;
    expect(filled()).toBe(1);
    await p.type('#subject', 'anders');
    expect(filled()).toBe(0);
  });
});
