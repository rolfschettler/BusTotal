import { Component, input } from '@angular/core';
import { TestBed } from '@angular/core/testing';
import { MapComponent } from '../../shared/map.component';
import { Page } from '../../testing/page';
import { RoutePlanningComponent } from './route-planning.component';

/** Die Karte lädt Kacheln aus dem Netz und wird hier nicht gebraucht */
@Component({ selector: 'app-map', template: '' })
class NoMapComponent {
  markers = input<unknown>();
  line = input<unknown>();
  dimmed = input<unknown>();
}

const hit = (label: string, lat = 48) => ({ label, lat, lon: 9.9, postal_code: null, city: null, country: 'DEU' });
const unique = (label: string, lat = 48) => ({ data: [hit(label, lat)], match: { status: 'unique', place: hit(label, lat), options: [], reason: null, message: '' } });
const route = {
  distance_m: 500000, empty_distance_m: 0, drive_s: 20000, elapsed_s: 24000, days: 1, geometry: [], legs: [], schedule: [], warnings: [], order: [], optimized: false,
};
const open = (query?: Record<string, string>) => {
  localStorage.removeItem('bustotal.planung.orte.v3');
  TestBed.overrideComponent(RoutePlanningComponent, { remove: { imports: [MapComponent] }, add: { imports: [NoMapComponent] } });
  return Page.open(RoutePlanningComponent, {
    query, answers: { '/api/depots': [], '/api/vehicles/choices': [], '/api/settings/pricing': { company_state: 'BW', trip_kinds: [], vehicle_types: [] } },
  });
};

describe('Streckenplanung bedienen', () => {
  const why = 'Für eine Änderung bitte zuerst die Rechnung stornieren.';
  for (const [name, query, url, body] of [
    ['neue Strecke', { journey: 'j1' }, '/api/journeys/j1', { quote: { locked: why }, sections: [] }],
    ['vorhandene Strecke', { journey: 'j1', section: 's1' }, '/api/journeys/j1/sections/s1', { locked: why }],
  ] as [string, Record<string, string>, string, object][]) {
    it(`Reise schon abgerechnet, ${name}: Statt der Planung stehen Grund und Rückweg da`, async () => {
      const p = await open(query);
      await p.answer('GET', url, body);
      expect(p.buttons('.next-step')).toEqual(['Zur Reise']);
      expect(p.text()).toContain(why);
      expect(p.root.querySelector('#placeFrom')).toBeNull();
      expect(p.buttons('.head-actions')).toEqual([]);
    });
  }

  const byHand = { id: 's1', kind: 'hinfahrt', title: 'Fahrt nach Ulm', vehicles: [], trip: null, own: null, destination: 'Ulm' };
  const dialog = async (p: Page<RoutePlanningComponent>, label: string) => {
    Array.from(document.querySelectorAll<HTMLButtonElement>('.modal-footer button')).find((b) => b.textContent!.trim() === label)!.click();
    // Der Dialog blendet aus: warten, bis er wirklich weg ist
    for (let i = 0; i < 40 && document.querySelector('.modal-body'); i++) await p.settle(20);
    await p.settle();
  };

  it('weitere Strecke, die vorhandene ist noch nicht geplant: Sie wird geplant statt doppelt angelegt', async () => {
    const p = await open({ journey: 'j1' });
    await p.answer('GET', '/api/journeys/j1', { id: 'j1', title: 'Ulm', quote: { locked: null, sections: [{ id: 's1', state: 'von_hand' }] }, sections: [byHand] });
    expect(document.querySelector('.modal-body')!.textContent).toContain('bleibt der Preis im Beleg');
    await dialog(p, 'Diese Strecke planen');
    await p.answer('GET', '/api/journeys/j1/sections/s1', {
      journey: { id: 'j1', title: 'Ulm' }, id: 's1', kind: 'hinfahrt', kind_label: 'Hinfahrt', title: 'Fahrt nach Ulm', pickup_place: null, destination: 'Ulm',
      start_on: null, surcharge_percent: 0, vehicles: [], figures: { loaded_km: 0, empty_km: 0, drive_s: 0, days: 1 }, tour: null, plan: null, locked: null, frozen_by: null,
    });
    expect(p.field('#placeTo').value).toBe('Ulm');
  });

  it('Strecke eines Busses planen: Orte und Rückfahrt aus „Neue Fahrt“ stehen da, Ausland ist änderbar, keine Anzahl', async () => {
    const p = await open({ journey: 'j1', section: 's1' });
    await p.answer('GET', '/api/journeys/j1/sections/s1', {
      journey: { id: 'j1', title: 'Fahrt nach Salzburg' }, id: 's1', kind: 'hinfahrt', kind_label: 'Hin und zurück', title: 'Fahrt nach Salzburg', pickup_place: 'Ulm', destination: 'Salzburg',
      start_on: '2027-02-10', surcharge_percent: 0, vehicles: [{ type: 'reisebus', count: 1 }], figures: { loaded_km: 0, empty_km: 0, drive_s: 0, days: 1 }, tour: null, plan: null, locked: null, frozen_by: null,
      one_way: false, by_route: { bus_no: 2, abroad: true, drivers: 1, included: false },
      order: { number: null, type: null, date_from: '2027-02-10', date_to: '2027-02-10', by_hand: false, date_fixed: false, locked: false, return_expected: true, depot_time: null, customer_time: null },
    });
    expect(p.text()).toContain('Sie planen die Strecke für Bus 2: Fahrt nach Salzburg.');
    expect([p.field('#placeFrom').value, p.field('#placeTo').value, p.field('#secDate').value]).toEqual(['Ulm', 'Salzburg', '2027-02-10']);
    expect((p.field('#roundTrip') as HTMLInputElement).checked).toBeTrue();
    expect((p.field('#secAbroad') as HTMLInputElement).checked).toBeTrue();
    expect(p.root.querySelector('#secCount0')).toBeNull();
    // Zwei Fahrer: Die Angabe geht mit in den Preis
    await p.type('#secDrivers', '2');
    expect(p.fixture.componentInstance.section()!.body().drivers).toBe(2);

    // Strg+S, solange der Cursor noch im Feld steht: Die getippten Kilometer gehen mit
    p.field('#valKm').focus();
    document.execCommand('insertText', false, '131');
    expect(p.fixture.componentInstance.section()!.figures().loaded_km).toBe(0);
    p.field('#valKm').dispatchEvent(new KeyboardEvent('keydown', { key: 's', ctrlKey: true, bubbles: true, cancelable: true }));
    expect(p.fixture.componentInstance.section()!.figures().loaded_km).toBe(131);
  });

  it('weitere Strecke ausdrücklich gewollt: Es entsteht eine neue', async () => {
    const p = await open({ journey: 'j1' });
    const answer = {
      id: 'j1', title: 'Ulm', date_from: '2027-02-10', date_to: '2027-02-10', quote: { locked: null, sections: [{ id: 's1', state: 'von_hand' }] },
      sections: [{ ...byHand, vehicles: [{ type: null, label: null, count: 2 }] }],
    };
    await p.answer('GET', '/api/journeys/j1', answer);
    await dialog(p, 'Weitere Strecke');
    await p.answer('GET', '/api/journeys/j1', answer);
    expect(document.querySelector('.modal-body')).toBeNull();
    const section = p.fixture.componentInstance.section()!;
    expect(section.isNew).toBeTrue();
    // Die Fahrt geht schon hin und zurück, an einem Tag, mit zwei Bussen
    expect(section.kind()).toBe('vor_ort');
    expect(section.date()).toBe('2027-02-10');
    expect(section.vehicles()).toEqual([{ type: '', count: 2 }]);
    expect(section.dirty()).toBeFalse();
  });

  it('ohne Orte ist „Strecke berechnen“ gesperrt und gesagt, was fehlt', async () => {
    const p = await open();
    expect(p.text()).toContain('Bitte Von und Nach eingeben.');
    await expectAsync(p.click('Strecke berechnen')).toBeRejectedWithError(/gesperrt/);
  });

  it('Orte tippen löst keine Anfrage aus und die Seite springt nicht', async () => {
    const p = await open();
    await p.type('#placeFrom', 'Ulm');
    await p.type('#placeTo', 'Villach');
    expect(p.jumps()).toEqual([]);
    p.http.expectNone(() => true);
  });

  it('Ort nicht gefunden: rot am Feld mit Meldung; beim Tippen wieder weg, ohne Sprung', async () => {
    const p = await open();
    await p.type('#placeFrom', 'Ulm');
    await p.type('#placeTo', 'Vilach');
    await p.click('Strecke berechnen');
    for (const r of p.http.match((q) => q.url === '/api/geocode')) {
      r.flush(r.request.params.get('q') === 'Ulm' ? unique('Ulm, BW') : { data: [], match: { status: 'not_found', place: null, options: [], reason: null, message: '' } });
    }
    await p.settle();
    expect(p.red()).toEqual(['placeTo']);
    expect(p.text()).toContain('Kein Ort zu „Vilach“ gefunden.');
    p.jumps();

    await p.type('#placeTo', 'Villach');
    expect(p.red()).toEqual([]);
    expect(p.text()).not.toContain('Kein Ort zu');
    expect(p.jumps()).toEqual([]);
    expect(document.activeElement).toBe(p.field('#placeTo'));

    // Ulm steht schon fest: nur noch der neue Text wird gesucht
    await p.click('Strecke berechnen');
    const again = p.http.match((q) => q.url === '/api/geocode');
    expect(again.length).toBe(1);
    again[0].flush(unique('Villach, KA', 46));
    await p.settle();
    const sent = await p.answer('POST', '/api/routes/calculate', route);
    expect(sent.stops.map((s: { lat: number }) => s.lat)).toEqual([48, 46]);
    expect(p.text()).toContain('Lenkzeit');
  });

  it('nach dem Berechnen geändert: Das alte Ergebnis ist als veraltet erkennbar', async () => {
    const p = await open();
    await p.type('#placeFrom', 'Ulm');
    await p.type('#placeTo', 'Villach');
    await p.click('Strecke berechnen');
    p.http.match((q) => q.url === '/api/geocode').forEach((r) => r.flush(unique('Ort')));
    await p.settle();
    await p.answer('POST', '/api/routes/calculate', route);
    expect(p.text()).not.toContain('gehören noch zur vorherigen Eingabe');

    await p.click('Zwischenhalt (über)');
    await p.type('[id^=placeVia]', 'Salzburg');
    expect(p.text()).toContain('gehören noch zur vorherigen Eingabe');
  });

  it('Server nicht erreichbar: verständliche Meldung, die Eingaben bleiben', async () => {
    const p = await open();
    await p.type('#placeFrom', 'Ulm');
    await p.type('#placeTo', 'Villach');
    await p.click('Strecke berechnen');
    p.http.match((q) => q.url === '/api/geocode').forEach((r) => !r.cancelled && r.flush('', { status: 504, statusText: 'Gateway' }));
    await p.settle();
    expect(p.text()).toContain('Der Server ist nicht erreichbar');
    expect(p.field('#placeTo').value).toBe('Villach');
  });
});
