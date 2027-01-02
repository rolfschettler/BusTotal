import { Router } from '@angular/router';
import { TestBed } from '@angular/core/testing';
import { TripLeg, TripOrder } from '../../core/trip-order.service';
import { Page } from '../../testing/page';
import { TripOrderFormComponent } from './trip-order-form.component';

const URL = '/api/trip-orders/o1';
const iso = (local: string) => new Date(local).toISOString();

const leg = (over: Partial<TripLeg> = {}): TripLeg => ({
  id: 'l1', title: 'Villach', pickup_place: 'Schulhof', destination: 'Villach', return_place: null, has_return: false, has_arrival: false, has_return_arrival: false,
  date_from: '2027-05-10', date_to: '2027-05-10', from_depot: true, to_depot: true, starts_at: iso('2027-05-10T06:00'), staging_at: null, departure_at: null, arrival_at: null,
  return_at: null, return_arrival_at: null, ends_at: iso('2027-05-10T20:00'), labels: { start: 'Abfahrt Betriebshof', end: 'Rückkehr Betriebshof', start_place: '', end_place: '' }, boardings: [], ...over,
});
const order = (over: Partial<TripOrder> = {}): TripOrder => ({
  id: 'o1', number: null, status: 'entwurf', status_label: 'Zu planen', title: 'Villach', vehicle_type: 'reisebus', vehicle_type_label: 'Reisebus', bus_no: 1, journey_id: 'j1',
  document_id: null, customer: null, date_from: '2027-05-10', date_to: '2027-05-10', legs: [leg()], starts_at: null, ends_at: null, passengers: null, vehicle: null, vehicle_id: null,
  external_company: null, external_plate: null, driver: null, driver_id: null, driver2: null, driver2_id: null, driver_note: null, notes: null, collective_only: false,
  billing_status: 'offen', warnings: [], siblings: [], next_step: { step: 'einteilen', label: 'Disponieren', text: 'Bus und Fahrer fehlen', soon: false } as TripOrder['next_step'], ...over,
}) as TripOrder;
const empty = () => order({ legs: [leg({ destination: null, date_from: null, date_to: null, starts_at: null, ends_at: null })] });
const open = (o = order()) => Page.open(TripOrderFormComponent, { id: 'o1', answers: { [URL]: o } });

describe('Fahrtauftrag bedienen', () => {
  it('der Kunde steht im Kopf und führt zum Kunden', async () => {
    const p = await open(order({ customer: { id: 'c1', display_name: 'Gymnasium', customer_number: 'K-1' } }));
    const line = p.root.querySelector('.form-head app-customer-line')!;
    expect(line.textContent).toContain('Kunde: Gymnasium');
    expect(line.querySelector('a')!.getAttribute('href')).toBe('/kunden/c1');
    expect(p.text()).toContain('Gehört zu');
  });

  it('regelmäßige Fahrt ohne Reise: kein leerer Kasten „Gehört zu“', async () => {
    const p = await open(order({ journey_id: null, unit_price: '110.00' }));
    expect(p.text()).not.toContain('Gehört zu');
  });

  const step = (s: string) => ({ step: s, label: null, text: 'x', soon: false }) as unknown as TripOrder['next_step'];

  it('ausgegeben: senden steht oben rechts, der Verlauf daneben', async () => {
    const mails = [{ id: 'm1', at: '2027-05-01T08:00:00Z', to: ['anna@fahrer.de'], subject: '', state: 'gesendet' as const, mode: 'live' as const, error: null, by: 'Rolf' }];
    const p = await open(order({ status: 'ausgegeben', number: 'FA-1', next_step: step('abwarten'), mails }));
    expect(p.buttons('.head-actions')).toContain('An Fahrer senden …');
    expect(p.text()).toContain('an anna@fahrer.de');
  });

  it('nach dem Ausgeben geändert: senden ist der nächste Schritt', async () => {
    const p = await open(order({ status: 'ausgegeben', number: 'FA-1', changed_at: '2027-05-01', next_step: step('informieren') }));
    expect(p.buttons('.next-step')).toEqual(['An Fahrer senden …']);
    expect(p.buttons('.head-actions')).not.toContain('An Fahrer senden …');
    await p.click('An Fahrer senden');
    p.http.expectOne((r) => r.url === URL + '/mail');
  });

  it('Bus bleibt am Ziel: neuer Bus gilt für alle Fahrten, das Fenster nennt ausgegebene Aufträge', async () => {
    const o = order({ stay: { count: 3, issued: ['Ausflug'] } });
    const p = await open(o);
    expect(p.text()).toContain('Bus und Fahrer gelten für alle 3 Fahrten.');
    await p.type('#external_company', 'Huber');
    await p.saveKey();
    expect(p.ask.calls.mostRecent().args[0].message).toContain('„Ausflug“');
    await p.answer('PUT', URL, o);
    expect(p.text()).toContain('Bus und Fahrer gelten jetzt für alle 3 Fahrten.');
  });

  it('Bus bleibt am Ziel: andere Angaben betreffen nur diese Fahrt', async () => {
    const o = order({ stay: { count: 2, issued: ['Ausflug'] } });
    const p = await open(o);
    await p.type('#passengers', '40');
    await p.saveKey();
    expect(p.ask).not.toHaveBeenCalled();
    await p.answer('PUT', URL, o);
    expect(p.text()).not.toContain('gelten jetzt für');
  });

  it('Festpreis: Ort und Ziel sind vereinbart und gesperrt, die Uhrzeiten frei', async () => {
    const p = await open(order({ legs: [leg({ agreed: true })] }));
    expect(p.field('#pickup_0').disabled).toBeTrue();
    expect(p.field('#destination_0').disabled).toBeTrue();
    expect(p.field('#start_0').disabled).toBeFalse();
    expect(p.text()).toContain('mit dem Auftrag vereinbart');
  });

  it('ohne Pflichtangaben gespeichert: alle rot mit Grund, Sprung zum ersten, nichts geht hinaus', async () => {
    const p = await open(empty());
    expect(p.red()).toEqual([]);
    await p.type('#passengers', '40');
    await p.click('Speichern');

    expect(p.red()).toEqual(['destination_0', 'from_0', 'to_0', 'start_0', 'end_0']);
    expect(p.text()).toContain('Bitte das Ziel angeben.');
    expect(p.jumps()).toEqual(['destination_0']);
    p.http.expectNone((r) => r.method === 'PUT');
  });

  it('Fehler der Reihe nach beheben: Die Seite springt dabei nie', async () => {
    const p = await open(empty());
    await p.type('#passengers', '40');
    await p.click('Speichern');
    p.jumps();

    await p.type('#destination_0', 'Villach');
    expect(p.red()).toEqual(['from_0', 'to_0', 'start_0', 'end_0']);
    // Bis folgt Von und ist damit ausgefüllt
    await p.type('#from_0', '2027-05-10');
    expect(p.field('#to_0').value).toBe('2027-05-10');
    expect(p.red()).toEqual(['start_0', 'end_0']);
    await p.type('#start_0', '06:00');
    await p.type('#end_0', '20:00');
    expect(p.red()).toEqual([]);
    expect(p.jumps()).toEqual([]);

    await p.saveKey();
    const sent = await p.answer('PUT', URL, order());
    expect(sent.legs[0]).toEqual(jasmine.objectContaining({ destination: 'Villach', date_from: '2027-05-10', date_to: '2027-05-10', starts_at: iso('2027-05-10T06:00'), ends_at: iso('2027-05-10T20:00') }));
    expect(p.text()).toContain('Gespeichert.');
  });

  it('nach dem Speichern hängen die Felder am neuen Stand', async () => {
    const p = await open();
    await p.type('#destination_0', 'Klagenfurt');
    await p.saveKey();
    await p.answer('PUT', URL, order({ legs: [leg({ destination: 'Klagenfurt' })] }));
    await p.type('#destination_0', 'Wien');
    await p.saveKey();
    expect((await p.answer('PUT', URL, order())).legs[0].destination).toBe('Wien');
  });

  it('Bezeichnung geleert: rot, beim Tippen wieder weg', async () => {
    const p = await open();
    await p.type('#title', '');
    await p.click('Speichern');
    expect(p.red()).toEqual(['title']);
    p.jumps();
    await p.type('#title', 'Ausflug');
    expect(p.red()).toEqual([]);
    expect(p.jumps()).toEqual([]);
  });

  it('Fehler des Servers an einem Zustieg: rot am richtigen Zustieg, auch nach dem Entfernen des oberen', async () => {
    const p = await open(order({ legs: [leg({ boardings: [{ kind: 'zustieg', place: 'Ulm', time: null, passengers: null }, { kind: 'zustieg', place: 'Laupheim', time: null, passengers: null }] as TripLeg['boardings'] })] }));
    await p.type('#boarding_passengers_1', '9');
    await p.saveKey();
    await p.answer('PUT', URL, { message: 'Fehler', errors: { 'legs.0.boardings.1.passengers': ['Bitte prüfen.'] } }, 422);
    expect(p.red()).toEqual(['boarding_passengers_1']);

    await p.click('Zeile 1 entfernen');
    expect(p.field('#boarding_place_0').value).toBe('Laupheim');
    expect(p.red()).toEqual(['boarding_passengers_0']);
  });

  it('ausgegeben: Vor dem Speichern einer Änderung an der Fahrt kommt der Hinweis auf den Fahrer', async () => {
    const p = await open(order({ status: 'ausgegeben', number: 'FA-1' }));
    await p.type('#destination_0', 'Wien');
    await p.saveKey();
    expect(p.ask).toHaveBeenCalledTimes(1);
    await p.answer('PUT', URL, order());
  });

  it('Buchhaltung sieht alles, kann aber nichts ändern', async () => {
    const p = await Page.open(TripOrderFormComponent, { id: 'o1', role: 'buchhaltung', answers: { [URL]: order() } });
    expect(p.field('#destination_0').disabled).toBeTrue();
    expect(p.text()).toContain('Nur Ansicht');
  });

  it('Tasten: nur der nächste Schritt steht im Kasten, alles andere oben rechts', async () => {
    const p = await open();
    expect(p.buttons('.next-step')).toEqual(['Disponieren']);
    expect(p.buttons('.head-actions')).toEqual(['Auf der Plantafel disponieren']);
  });

  it('Tasten geplant: Ausgeben im Kasten, Drucken oben rechts', async () => {
    const p = await open(order({ status: 'disponiert', next_step: { step: 'ausgeben', label: 'An Fahrer ausgeben', text: '', soon: false } as TripOrder['next_step'] }));
    expect(p.buttons('.next-step')).toEqual(['An Fahrer ausgeben …']);
    expect(p.buttons('.head-actions')).toEqual(['Drucken']);
  });

  it('Fahrt vorbei: Die Rechnung entsteht direkt von hier, auch vor der Rückerfassung', async () => {
    const p = await open(order({ status: 'ausgegeben', number: 'FA-1', invoice: null, invoice_from: 'ab1',
      next_step: { step: 'erfassen', label: 'Rückerfassen', text: 'Die Fahrt ist vorbei', soon: true } as TripOrder['next_step'] }));
    expect(p.buttons('.next-step')).toEqual(['Rückerfassen']);
    expect(p.text()).toContain('Danach kommt die Rechnung.');
    const go = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    await p.click('Rechnung erstellen');
    const r = p.http.expectOne('/api/documents/ab1/convert');
    expect(r.request.body).toEqual({ type: 'rechnung' });
    r.flush({ id: 're1' });
    expect(go.calls.mostRecent().args[0]).toEqual(['/belege', 're1']);
  });

  it('Bus, Fahrer 1 und Fahrer 2 stehen nebeneinander in der Einteilung', async () => {
    const p = await open(order({}));
    const section = p.root.querySelector('#vehicle_id')!.closest('section')!;
    expect(Array.from(section.querySelectorAll('label')).map((l) => l.textContent!.trim())).toEqual(['Eigenes Fahrzeug', 'Fahrer 1', 'Fahrer 2', 'Personen']);
  });

  it('ein anderer Bus ist noch nicht rückerfasst: Der Kasten führt dorthin statt zur Rechnung', async () => {
    const p = await open(order({ status: 'erledigt', number: 'FA-1', invoice: null, invoice_from: null, invoice_buses: 2,
      next_step: { step: 'berechnen', label: 'Bus 2 rückerfassen', text: 'Bus 2 ist noch nicht rückerfasst. Danach kommt eine gemeinsame Rechnung', soon: false, document_id: 'ab1', trip: { id: 't2', report: true } } as TripOrder['next_step'] }));
    expect(p.buttons('.next-step')).toEqual(['Bus 2 rückerfassen']);
    expect(p.buttons('.head-actions')).not.toContain('Rechnung erstellen');
    const go = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    await p.click('Bus 2 rückerfassen');
    expect(go.calls.mostRecent().args[0]).toEqual(['/fahrtauftraege', 't2', 'rueckerfassung']);
  });

  it('rückerfasst: „Rechnung erstellen“ steht nur im Kasten und legt sie an', async () => {
    const p = await open(order({ status: 'erledigt', number: 'FA-1', invoice: null, invoice_from: 'ab1',
      next_step: { step: 'berechnen', label: 'Rechnung erstellen', text: 'Noch keine Rechnung', soon: true, document_id: 'ab1', create_from: 'ab1' } as TripOrder['next_step'] }));
    expect(p.buttons('.next-step')).toEqual(['Rechnung erstellen']);
    expect(p.buttons('.head-actions')).not.toContain('Rechnung erstellen');
    await p.click('Rechnung erstellen');
    p.http.expectOne('/api/documents/ab1/convert').flush({ message: 'Zu diesem Auftrag gibt es schon eine Rechnung.' }, { status: 422, statusText: 'x' });
    await p.settle();
    expect(p.root.querySelector('.next-step button')!.hasAttribute('disabled')).toBeFalse();
  });

  it('zwei Busse, Fahrt vorbei, nie ausgegeben: Die Rechnung gilt für beide, ausgeben geht nicht mehr', async () => {
    const past = { date_from: '2020-01-01', date_to: '2020-01-01', invoice: { id: 're1', number: null }, invoice_from: null, invoice_buses: 2,
      next_step: { step: 'erfassen', label: 'Rückerfassen', text: 'Die Fahrt ist vorbei', soon: true } as TripOrder['next_step'] };
    const p = await open(order({ status: 'disponiert', ...past }));
    expect(p.buttons('.head-actions')).toEqual(['Drucken']);
    expect(p.text()).toContain('Rechnung für beide Busse (Entwurf)');
    expect(p.text()).toContain('Danach schreiben Sie die Rechnung fest.');
  });

  it('festgeschriebene Rechnung für zwei Busse: ohne Nummer, sonst passt der Text nicht in die Taste', async () => {
    const p = await open(order({ status: 'erledigt', number: 'FA-1', invoice: { id: 're1', number: 'RE-2026-00015' }, invoice_from: null, invoice_buses: 2 }));
    expect(p.root.querySelector('.side-stack a[href="/belege/re1"]')!.textContent!.trim()).toBe('Rechnung für beide Busse');
  });

  it('Rechnung vorhanden: Verweis statt Taste', async () => {
    const p = await open(order({ status: 'ausgegeben', number: 'FA-1', invoice: { id: 're1', number: null }, invoice_from: null }));
    expect(p.text()).toContain('Rechnung (Entwurf)');
    expect(p.buttons('.head-actions')).not.toContain('Rechnung erstellen');
  });

  for (const step of ['abwarten', 'erfassen']) {
    it(`Rückerfassen (${step === 'abwarten' ? 'Fahrt läuft' : 'Fahrt ist vorbei'}): Die Taste öffnet das Erfassungsblatt`, async () => {
      const p = await open(order({ status: 'ausgegeben', number: 'FA-1',
        next_step: { step, label: step === 'erfassen' ? 'Rückerfassen' : null, text: '', soon: false, report_from: '2027-05-10', report_open: true } as TripOrder['next_step'] }));
      const go = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
      await p.click('Rückerfassen');
      expect(go.calls.mostRecent().args[0]).toEqual(['/fahrtauftraege', 'o1', 'rueckerfassung']);
    });
  }

  for (const changed_at of [null, '2027-05-01']) {
    it(`Tasten ausgegeben${changed_at ? ' und danach geändert' : ''}: Drucken bleibt oben rechts, der Kasten sagt, was kommt`, async () => {
      const p = await open(order({ status: 'ausgegeben', number: 'FA-1', changed_at,
        next_step: { step: 'abwarten', label: null, text: 'Beim Fahrer', soon: false, report_from: '2027-05-10', report_open: false } as TripOrder['next_step'] }));
      expect(p.buttons('.next-step')).toEqual(changed_at ? ['An Fahrer senden …'] : []);
      expect(p.buttons('.head-actions')).toEqual(['Ausgabe zurücknehmen …', ...(changed_at ? [] : ['An Fahrer senden …']), 'Drucken']);
      expect(p.text()).toContain('Danach: Rückerfassung ab 10.05.2027');
    });
  }
});
