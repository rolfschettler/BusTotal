import { ActivatedRoute, Router, convertToParamMap } from '@angular/router';
import { of } from 'rxjs';
import { Page } from '../../testing/page';
import { RideFormComponent } from './ride-form.component';

const quote = { draft_id: null, issued_id: null, sections: [], action: null, pending: 0, locked: null };
const stay = (pricing: string) => ({ id: 's1', title: 'Wien', pricing, home: true, date_from: '2027-05-10', date_to: '2027-05-12' });
const main = (pricing = 'fest') => ({
  id: 's1', kind: 'hinfahrt', kind_label: 'Hin- und Rückfahrt', title: 'Wien', start_on: '2027-05-10', vehicles: [], trip: null, pickup_place: 'Schulhof', destination: 'Wien',
  ride: { id: 'r1', way: 'hin_rueck', pricing, price: 1500, abroad: true, bus_numbers: [1], included: false, ends_on: '2027-05-12' },
});
const journey = (over: object = {}) => ({ id: 'j1', title: 'Klassenfahrt', collection: true, buses: [], sections: [], documents: [], trip_order_list: [], quote, ...over });
const withMain = (pricing = 'fest') => journey({ sections: [main(pricing)], buses: [{ no: 1, type: 'reisebus', type_label: 'Reisebus', stays: [stay(pricing)] }] });
const open = (j: object, section?: string) => {
  const params = convertToParamMap({ id: 'j1', ...(section ? { section } : {}) });
  const query = convertToParamMap({});
  return Page.open(RideFormComponent, {
    answers: { '/api/journeys/j1': j, '/api/settings/pricing': { vehicle_types: [{ value: 'reisebus', label: 'Reisebus' }, { value: 'midibus', label: 'Midibus' }] } },
    providers: [{ provide: ActivatedRoute, useValue: { paramMap: of(params), queryParamMap: of(query), snapshot: { paramMap: params, queryParamMap: query } } }],
  });
};
const click = async (p: Page<RideFormComponent>, id: string) => { p.root.querySelector<HTMLInputElement>(id)!.click(); await p.settle(); };
const goes = (p: Page<RideFormComponent>) => spyOn(p.fixture.debugElement.injector.get(Router), 'navigate').and.resolveTo(true);

describe('Fahrt zur Reise hinzufügen', () => {
  it('erste Fahrt: leere Pflichtfelder rot, nach Strecke weiter zur Planung', async () => {
    const p = await open(journey());
    const navigate = goes(p);
    await p.click('Fahrt hinzufügen');
    expect(p.red()).toEqual(['rPickup', 'rDestination', 'rFrom', 'rTo', 'rFixed', 'rRoute']);
    await click(p, '#rRoute');
    expect(p.root.querySelector('#rPrice')).toBeNull();
    await p.type('#rPickup', 'Schulhof');
    await p.type('#rDestination', 'Wien');
    await p.type('#rFrom', '2027-05-10');
    await p.type('#rNew', '2');
    await p.click('Weiter zur Strecke');
    const sent = await p.answer('POST', '/api/journeys/j1/rides', { ...journey(), ride: { id: 's1', by_route: true } });
    expect(sent).toEqual({ way: 'hin_rueck', pickup_place: 'Schulhof', destination: 'Wien', date_from: '2027-05-10', date_to: '2027-05-10', abroad: false, bus_numbers: [], new_buses: 2, vehicle_type: 'reisebus', pricing: 'strecke', price: null });
    expect(navigate).toHaveBeenCalledWith(['/streckenplanung'], { queryParams: { journey: 'j1', section: 's1' } });
  });

  it('Ausflug mit demselben Bus: keine eigene Abrechnung, der Abholort ist das Reiseziel', async () => {
    const p = await open(withMain());
    goes(p);
    expect(p.field('#rWay').value).toBe('vor_ort');
    expect(p.field('#rPickup').value).toBe('Wien');
    expect(p.root.querySelector('#rFixed')).toBeNull();
    expect(p.text()).toContain('Der Ausflug ist im Festpreis enthalten.');
    expect(p.text()).not.toContain('am Betriebshof');
    await p.type('#rDestination', 'Schönbrunn');
    await p.type('#rFrom', '2027-05-11');
    await p.click('Fahrt hinzufügen');
    const sent = await p.answer('POST', '/api/journeys/j1/rides', { ...withMain(), ride: { id: 's2', by_route: false } });
    expect(sent).toEqual(jasmine.objectContaining({ way: 'vor_ort', bus_numbers: [1], new_buses: 0, pricing: null, price: null }));
  });

  it('Ausflug mit anderem Bus: eigene Abrechnung und Preis Pflicht, Serverfehler am Feld', async () => {
    const p = await open(withMain('strecke'));
    await click(p, '#rBus1');
    await p.type('#rNew', '1');
    expect(p.text()).toContain('Die Fahrt beginnt und endet deshalb am Betriebshof');
    await p.type('#rDestination', 'Schönbrunn');
    await p.type('#rFrom', '2027-06-11');
    await click(p, '#rFixed');
    await p.click('Fahrt hinzufügen');
    expect(p.red()).toEqual(['rPrice']);
    await p.type('#rPrice', '300');
    await p.click('Fahrt hinzufügen');
    await p.answer('POST', '/api/journeys/j1/rides', { message: 'x', errors: { date_from: ['Der Ausflug liegt nicht in der Reise.'] } }, 422);
    expect(p.red()).toEqual(['rFrom']);
    expect(p.text()).toContain('Der Ausflug liegt nicht in der Reise.');
  });

  it('derselbe Bus außerhalb seiner Reisetage: kommt vom Betriebshof und braucht eine Abrechnung', async () => {
    const p = await open(withMain());
    await p.type('#rDestination', 'Graz');
    await p.type('#rFrom', '2027-05-20');
    expect(p.text()).toContain('Dieser Bus steht dann nicht am Reiseziel');
    await p.click('Fahrt hinzufügen');
    expect(p.red()).toEqual(['rFixed', 'rRoute']);
  });

  it('nach der Hinfahrt: Rückfahrt mit getauschten Orten, der Tag bleibt offen', async () => {
    const out = main('strecke');
    const p = await open(journey({ date_from: '2027-05-10', date_to: '2027-05-10', buses: [{ no: 1, type: 'reisebus', type_label: 'Reisebus', stays: [] }], sections: [{ ...out, ride: { ...out.ride, way: 'hin', ends_on: '2027-05-10' } }] }));
    expect(['#rWay', '#rPickup', '#rDestination', '#rFrom', '#rTo'].map((f) => p.field(f).value)).toEqual(['rueck', 'Wien', 'Schulhof', '', '']);
  });

  it('kein Bus gewählt: Die Auswahl ist rot', async () => {
    const p = await open(withMain());
    await click(p, '#rBus1');
    await p.click('Fahrt hinzufügen');
    expect(p.text()).toContain('Bitte wählen, welcher Bus fährt.');
  });

  it('Festpreis ändern: gespeicherte Angaben stehen da, die Abrechnung wechselt nicht', async () => {
    const p = await open(withMain(), 's1');
    const navigate = goes(p);
    expect(p.field('#rTo').value).toBe('2027-05-12');
    expect(p.root.querySelector('#rRoute')).toBeNull();
    await p.type('#rPrice', '1600');
    await p.saveKey();
    expect(await p.answer('PUT', '/api/journeys/j1/rides/s1', withMain())).toEqual(jasmine.objectContaining({ pricing: 'fest', price: 1600, abroad: true, bus_numbers: [1] }));
    expect(navigate).toHaveBeenCalledWith(['/reisen', 'j1'], { state: { rideSaved: true } });
  });

  it('einzelne Fahrt oder fester Auftrag: statt des Formulars der Grund', async () => {
    const p = await open(journey({ collection: false }));
    expect(p.root.querySelector('#rideForm')).toBeNull();
    expect(p.text()).toContain('Das ist eine einzelne Fahrt');
  });
});
