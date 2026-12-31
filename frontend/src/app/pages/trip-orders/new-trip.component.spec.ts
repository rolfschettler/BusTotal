import { Router } from '@angular/router';
import { Page } from '../../testing/page';
import { NewTripComponent } from './new-trip.component';

const kinds = [{ value: 'gelegenheit', label: 'Gelegenheitsverkehr', may_be_reduced: false }, { value: 'schule', label: 'Schülerfahrt', may_be_reduced: true }];
const types = [{ value: 'reisebus', label: 'Reisebus' }, { value: 'midibus', label: 'Midibus' }];
const school = { id: 'c1', display_name: 'Realschule', customer_number: 'K-1', company_name: 'Realschule' };
const start = (o: { role?: string; query?: Record<string, string> } = {}) =>
  Page.open(NewTripComponent, { ...o, answers: { '/api/settings/pricing': { trip_kinds: kinds, vehicle_types: types }, '/api/customers/c1': school } });
/** Mit Festpreis, der Wahl der meisten Fahrten */
const open = async (o: { role?: string; query?: Record<string, string> } = {}) => {
  const p = await start(o);
  if (p.root.querySelector('#nFixed')) await choose(p, '#nFixed');
  return p;
};
const goes = (p: Page<NewTripComponent>) => spyOn(p.fixture.debugElement.injector.get(Router), 'navigate').and.resolveTo(true);

async function pickCustomer(p: Page<NewTripComponent>) {
  await p.type('#nCustomer', 'Rea');
  await p.settle(120);
  await p.answer('GET', '/api/customers', { data: [school], total: 1 });
  p.root.querySelector<HTMLButtonElement>('.list-group-item')!.click();
  await p.settle();
}
async function choose(p: Page<NewTripComponent>, id: string) {
  p.root.querySelector<HTMLInputElement>(id)!.click();
  await p.settle();
}

describe('Neue Fahrt bedienen', () => {
  it('ohne Wahl der Abrechnung: Die Frage ist rot, eine Wahl nimmt den Fehler weg', async () => {
    const p = await start({ query: { kunde: 'c1' } });
    expect(p.text()).not.toContain('Hat der Kunde schon zugesagt?');
    await p.type('#nPickup', 'Schulhof');
    await p.type('#nDestination', 'Ulm');
    await p.type('#nFrom', '2027-02-10');
    await p.click('Fahrt anlegen');
    expect(p.red()).toEqual(['nFixed', 'nRoute']);
    // Die Frage steht als letzte im farbigen Block, nicht darüber: Dort wurde sie übersehen
    const block = p.root.querySelector('.form-core')!;
    expect(block.querySelector('#nRoute')).not.toBeNull();
    expect(block.querySelector('#nAbroad')!.compareDocumentPosition(block.querySelector('#nFixed')!) & Node.DOCUMENT_POSITION_FOLLOWING).toBeTruthy();
    expect(p.text().split('Bitte wählen, wie die Fahrt abgerechnet wird.').length).toBe(2);
    await choose(p, '#nRoute');
    expect(p.red()).toEqual([]);
    expect(p.text()).not.toContain('Bitte die markierten Felder korrigieren.');
    p.http.expectNone((r) => r.method === 'POST');
  });

  it('nach Strecke: kein Preis und keine Zusage, weiter geht es auf der Reise', async () => {
    const p = await start({ query: { kunde: 'c1' } });
    const navigate = goes(p);
    await choose(p, '#nRoute');
    expect(p.root.querySelector('#nPrice')).toBeNull();
    expect(p.root.querySelector('#nYes')).toBeNull();
    await p.type('#nPickup', 'Schulhof');
    await p.type('#nDestination', 'Ulm');
    await p.type('#nFrom', '2027-02-10');
    await p.type('#nBuses', '2');
    await p.click('Weiter zur Strecke');
    expect(await p.answer('POST', '/api/new-trip', { document_id: null, number: null, trip_order_ids: [], journey_id: 'j1' }, 201)).toEqual({
      pricing: 'strecke', customer_id: 'c1', pickup_place: 'Schulhof', destination: 'Ulm', date_from: '2027-02-10', date_to: '2027-02-10', one_way: false, abroad: false, vehicle_type: 'reisebus', buses: 2,
    });
    expect(navigate).toHaveBeenCalledOnceWith(['/reisen', 'j1']);
  });

  it('leer abgeschickt: Pflichtfelder rot, Preis nur bei einer Zusage, nichts geht hinaus', async () => {
    const p = await open();
    await p.click('Angebot erstellen');
    expect(p.red()).toEqual(['nCustomer', 'nPickup', 'nDestination', 'nFrom', 'nTo']);

    await choose(p, '#nYes');
    await p.click('Auftrag anlegen');
    expect(p.red()).toEqual(['nCustomer', 'nPickup', 'nDestination', 'nFrom', 'nTo', 'nPrice']);
    // Doch nur ein Angebot: Der Preis ist kein Fehler mehr
    await choose(p, '#nNo');
    expect(p.red()).not.toContain('nPrice');
    p.http.expectNone((r) => r.method === 'POST');
  });

  it('Kunde nicht gefunden: Das steht da', async () => {
    const p = await open();
    await p.type('#nCustomer', 'Ansbach');
    await p.settle(320);
    await p.answer('GET', '/api/customers', { data: [], total: 0 });
    expect(p.text()).toContain('Keine Kunden zu dieser Suche gefunden.');
    await p.type('#nCustomer', 'Ansbacher');
    expect(p.text()).not.toContain('Keine Kunden zu dieser Suche gefunden.');
  });

  it('die Meldung oben verschwindet erst, wenn alle Felder berichtigt sind', async () => {
    const p = await open();
    await p.click('Angebot erstellen');
    expect(p.text()).toContain('Bitte die markierten Felder korrigieren.');
    await p.type('#nPickup', 'Schulhof');
    await p.type('#nDestination', 'Ulm');
    await p.type('#nFrom', '2027-02-12');
    expect(p.text()).toContain('Bitte die markierten Felder korrigieren.');
    await pickCustomer(p);
    expect(p.red()).toEqual([]);
    expect(p.text()).not.toContain('Bitte die markierten Felder korrigieren.');
  });

  it('die Rückkehr folgt der Abreise, bis man sie selbst einträgt', async () => {
    const p = await open();
    await p.type('#nFrom', '2027-02-12');
    expect(p.field('#nTo').value).toBe('2027-02-12');
    await p.type('#nFrom', '2027-02-10');
    expect(p.field('#nTo').value).toBe('2027-02-10');
    await p.type('#nTo', '2027-02-14');
    await p.type('#nFrom', '2027-02-11');
    expect(p.field('#nTo').value).toBe('2027-02-14');
  });

  it('zugesagt: legt den Auftrag an und öffnet den ersten Fahrtauftrag', async () => {
    const p = await open();
    const navigate = goes(p);
    await pickCustomer(p);
    await p.type('#nPickup', 'Schulhof');
    await p.type('#nDestination', 'Ulm');
    await p.type('#nFrom', '2027-02-10');
    await p.type('#nBuses', '2');
    await choose(p, '#nAbroad');
    expect(p.text()).toContain('Kilometerstände an der Grenze');
    await choose(p, '#nYes');
    expect(p.text()).toContain('Es entstehen 2 Fahrtaufträge');
    await p.type('#nPrice', '1450.5');
    await p.saveKey();

    const created = { document_id: 'd1', number: 'AB-1', trip_order_ids: ['o1', 'o2'] };
    expect(await p.answer('POST', '/api/new-trip', created, 201)).toEqual({
      pricing: 'fest', customer_id: 'c1', pickup_place: 'Schulhof', destination: 'Ulm', date_from: '2027-02-10', date_to: '2027-02-10', one_way: false, abroad: true, vehicle_type: 'reisebus', buses: 2, price: 1450.5, trip_kind: 'gelegenheit', confirmed: true,
    });
    expect(navigate).toHaveBeenCalledOnceWith(['/fahrtauftraege', 'o1'], { state: { created } });
  });

  it('noch keine Zusage: öffnet das Angebot, auch ohne Preis', async () => {
    const p = await open({ query: { kunde: 'c1' } });
    const navigate = goes(p);
    expect(p.field('#nCustomer').value).toBe('Realschule (K-1)');
    await p.type('#nPickup', 'Schulhof');
    await p.type('#nDestination', 'Ulm');
    await p.type('#nFrom', '2027-02-10');
    await p.click('Angebot erstellen');
    const sent = await p.answer('POST', '/api/new-trip', { document_id: 'd1', number: null, trip_order_ids: [] }, 201);
    expect(sent).toEqual(jasmine.objectContaining({ price: null, confirmed: false }));
    expect(navigate).toHaveBeenCalledOnceWith(['/belege', 'd1']);
  });

  it('Fehler des Servers: rot am Feld, die Eingaben bleiben', async () => {
    const p = await open({ query: { kunde: 'c1' } });
    await p.type('#nPickup', 'Schulhof');
    await p.type('#nDestination', 'Ulm');
    await p.type('#nFrom', '2027-02-10');
    await p.click('Angebot erstellen');
    await p.answer('POST', '/api/new-trip', { message: 'Fehler', errors: { destination: ['Bitte prüfen.'] } }, 422);
    expect(p.red()).toEqual(['nDestination']);
    expect(p.field('#nDestination').value).toBe('Ulm');
  });

  it('die Buchhaltung sieht keine Wege, die ihr verschlossen sind', async () => {
    const p = await open({ role: 'buchhaltung' });
    expect(p.text()).not.toContain('Neue Reise planen');
    // Strecken plant nur die Disposition
    expect(p.root.querySelector('#nRoute')).toBeNull();
    expect(p.root.querySelector('#nPrice')).not.toBeNull();
  });
});
