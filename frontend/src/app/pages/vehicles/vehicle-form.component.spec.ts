import { Vehicle } from '../../core/vehicle.service';
import { Page } from '../../testing/page';
import { VehicleFormComponent } from './vehicle-form.component';

const URL = '/api/vehicles/v1';
const block = { id: 'b1', type: 'werkstatt', start_date: '2027-02-12', end_date: '2027-02-14', notes: 'Getriebe' };
const vehicle = (over: Partial<Vehicle> = {}) => ({ id: 'v1', fleet_number: 'B-01', license_plate: 'UL-AB 1', type: 'reisebus', seats: 50, equipment: [], deadlines: [], blocks: [], blocked_today: false, deleted_at: null, is_demo: false, ...over }) as unknown as Vehicle;
const options = { types: [{ value: 'reisebus', label: 'Reisebus' }], equipment: [], block_types: [{ value: 'werkstatt', label: 'Werkstatt' }, { value: 'sonstige', label: 'Gesperrt' }] };
const open = (v = vehicle(), role = 'disponent') => Page.open(VehicleFormComponent, { id: 'v1', role, answers: { [URL]: v, '/api/vehicles/options': options } });

describe('Fahrzeug bedienen: Werkstatt und Sperren', () => {
  it('sperrt einen Bus, fehlende und falsche Tage werden rot', async () => {
    const p = await open();
    await p.click('Werkstatt und Sperren (0)');
    expect(p.text()).toContain('Keine Sperren.');
    await p.click('Bus sperren');
    await p.saveKey();
    expect(p.text()).toContain('Bitte den ersten Tag angeben.');
    p.http.expectNone((r) => r.method === 'POST');
    await p.type('#a_start', '2027-02-12');
    await p.type('#a_end', '2027-02-11');
    await p.saveKey();
    expect(p.text()).toContain('Das Ende liegt vor dem Beginn.');
    await p.type('#a_end', '2027-02-14');
    await p.saveKey();
    expect(await p.answer('POST', URL + '/blocks', block)).toEqual({ type: 'werkstatt', start_date: '2027-02-12', end_date: '2027-02-14', notes: null });
    await p.answer('GET', URL, vehicle({ blocks: [block], blocked_today: true }));
    expect(p.text()).toContain('Sperre gespeichert.');
    expect(p.text()).toContain('Werkstatt und Sperren (1)');
    expect(p.text()).toContain('Heute gesperrt');
    expect(p.text()).toContain('Getriebe');
  });

  it('die Buchhaltung sieht die Sperren, ändert sie aber nicht', async () => {
    const p = await open(vehicle({ blocks: [block] }), 'buchhaltung');
    await p.click('Werkstatt und Sperren (1)');
    expect(p.text()).toContain('Getriebe');
    expect(p.text()).not.toContain('Bus sperren');
  });
});
