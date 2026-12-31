import { TripReportData } from '../../core/trip-report.service';
import { Page } from '../../testing/page';
import { TripReportComponent } from './trip-report.component';

const URL = '/api/trip-orders/o1/report';
const time = (event: string, km: number | null = null) => ({ event, date: '2026-12-25', place: 'Ehingen', time: '06:00', km, leg: 'befoerderung' as const });

function data(report: Partial<TripReportData['report']> = {}, order: Partial<TripReportData['order']> = {}): TripReportData {
  return {
    order: {
      id: 'o1', number: null, title: 'Villach', bus_no: 1, status: 'disponiert', status_label: 'Geplant', cancelled_at: null, billing_status: 'offen',
      date_from: '2026-12-25', date_to: '2026-12-27', journey_id: null, customer: 'Gymnasium', vehicle: 'B-02', external_company: null, drivers: ['Brandl, Peter'], passengers: '40', ...order,
    },
    report: {
      legs: [{ id: 'l1', title: 'Villach', date_from: '2026-12-25', date_to: '2026-12-27', planned_times: { 'Abfahrt Betriebshof': '25.12.2026 06:00' }, planned_km: 900,
        times: [time('Abfahrt Betriebshof'), time('Ankunft Ziel'), time('Abfahrt Rückreise'), time('Ende am Betriebshof')] }],
      borders: [], extras: [], costs: [], actual_passengers: null, report_notes: null, saved: true, editable: true, due: true,
      missing: ['km-Stand am Anfang (erste Zeile)', 'km-Stand am Ende (letzte Zeile)'],
      missing_fields: { 'legs.0.times.0.km': 'Bitte den km-Stand am Anfang eintragen.', 'legs.0.times.3.km': 'Bitte den km-Stand am Ende eintragen.' },
      warnings: [], ...report,
    },
    choices: { categories: [{ value: 'maut', label: 'Maut', travel_service: false, charge_customer: true }, { value: 'hotel', label: 'Hotel', travel_service: true, charge_customer: true }, { value: 'treibstoff', label: 'Treibstoff', travel_service: false, charge_customer: false }], default_tax_rate: 19, tax_rates: [19, 7, 0] },
  };
}

const complete = { missing: [], missing_fields: {} };
const open = (d = data()) => Page.open(TripReportComponent, { id: 'o1', answers: { [URL]: d } });
type P = Page<TripReportComponent>;
const km = (p: P, row: number) => p.root.querySelectorAll<HTMLInputElement>('input[aria-label="km-Stand"]')[row];
const redRows = (p: P) => Array.from(p.root.querySelectorAll('tbody tr')).flatMap((r, i) => (r.querySelector('[formcontrolname=km].is-invalid') ? [i] : []));

describe('Rückerfassung bedienen', () => {
  it('öffnet eine unvollständige Rückerfassung mit roten Pflichtfeldern und springt zum ersten', async () => {
    const p = await open();

    expect(redRows(p)).toEqual([0, 3]);
    expect(p.text()).toContain('Es fehlen Pflichtangaben: km-Stand am Anfang (erste Zeile), km-Stand am Ende (letzte Zeile).');
    expect(p.jumps()).toEqual(['km-Stand']);
    expect(document.activeElement).toBe(km(p, 0));
  });

  it('zeigt Datum, Bus, Fahrer und Kunde oben als eigenen Block', async () => {
    const p = await open(data({}, { journey_id: 'j1', bus_no: 2 }));
    const facts = Array.from(p.root.querySelectorAll('.sheet-facts > div')).map((d) => Array.from(d.children).map((c) => c.textContent!.trim()));
    expect(facts).toEqual([['Datum', '25.12.2026 – 27.12.2026'], ['Bus', 'B-02', 'Bus 2 dieser Reise'], ['Fahrer', 'Brandl, Peter'], ['Kunde', 'Gymnasium']]);
  });

  it('Fahrt ins Ausland: km-Stand auch beim Ein- und Ausstieg der Gäste Pflicht', async () => {
    const d = data({ abroad: true });
    const at = (event: string, leg: 'betriebshof' | 'befoerderung') => ({ ...time(event), leg });
    d.report.legs[0].times = [at('Abfahrt Betriebshof', 'betriebshof'), at('Abfahrt erster Halt', 'betriebshof'), at('Ankunft Ziel', 'befoerderung'), at('Ankunft Rückreise', 'befoerderung'), at('Ende am Betriebshof', 'betriebshof')];
    const p = await open(d);
    expect([0, 1, 2, 3, 4].map((i) => km(p, i).getAttribute('aria-required'))).toEqual(['true', 'true', 'false', 'true', 'true']);
  });

  it('Fremdunternehmer nach Strecke: Fehlen die Kilometer, ist das Feld rot; eingetragen gehen sie mit', async () => {
    const d = data({ asks_driven_km: true, driven_km: null, missing: ['Gefahrene Kilometer'], missing_fields: { driven_km: 'Bitte die gefahrenen Kilometer eintragen.' } }, { external_company: 'Reisen Huber' });
    const p = await open(d);
    expect(p.red()).toEqual(['driven_km']);
    await p.type('#driven_km', '380');
    expect(p.red()).toEqual([]);
    await p.saveKey();
    expect(await p.answer('PUT', URL, d)).toEqual(jasmine.objectContaining({ driven_km: 380 }));
  });

  it('noch nie gespeichert oder Fahrt läuft noch: nichts ist rot', async () => {
    const p = await open(data({ saved: false }));
    expect(p.red()).toEqual([]);
    expect(p.jumps()).toEqual([]);
  });

  it('Fahrt kommt erst noch: Das Blatt sagt, ab wann man eintragen kann', async () => {
    const p = await open(data({ saved: false, editable: false }, { status: 'ausgegeben', date_from: '2099-01-30', date_to: '2099-01-30' }));
    expect(p.text()).toContain('Die Fahrt ist erst am 30.01.2099. Ab diesem Tag können Sie hier eintragen');
  });

  it('beim Tippen verschwindet das Rot an diesem Feld, die Seite bleibt stehen', async () => {
    const p = await open();
    p.jumps();

    await p.type(km(p, 0), '154000');

    expect(km(p, 0).value).toBe('154000');
    expect(redRows(p)).toEqual([3]);
    expect(p.jumps()).toEqual([]);

    await p.type(km(p, 3), '154900');
    expect(p.red()).toEqual([]);
    expect(p.text()).not.toContain('Es fehlen Pflichtangaben');
  });

  it('verschwindet ein Fehlertext, behalten alle Spalten ihre Breite', async () => {
    const p = await open();
    const widths = () => Array.from(p.root.querySelectorAll<HTMLElement>('thead th')).slice(0, 7).map((th) => Math.round(th.offsetWidth));
    const before = widths();
    await p.type(km(p, 0), '1');
    await p.type(km(p, 3), '2');
    expect(p.red()).toEqual([]);
    expect(widths()).toEqual(before);
  });

  it('Zeile entfernt oder eingefügt: rot bleibt das Feld in der letzten Zeile', async () => {
    const p = await open();
    await p.click('Zeile 2 entfernen');
    expect(redRows(p)).toEqual([0, 2]);

    await p.click('Zeile');
    expect(redRows(p)).toEqual([0, 3]);
  });

  it('Speichern mit Lücken: gespeichert, aber als Fehler gemeldet; vollständig: grün und bereit zum Abschließen', async () => {
    const p = await open();
    await p.type(km(p, 0), '1000');
    await p.click('Speichern');
    const half = data({ missing: ['km-Stand am Ende (letzte Zeile)'], missing_fields: { 'legs.0.times.3.km': 'Bitte den km-Stand am Ende eintragen.' } });
    half.report.legs[0].times[0].km = 1000;
    const sent = await p.answer('PUT', URL, half);
    expect(sent.legs[0].times[0].km).toBe(1000);
    expect(p.text()).toContain('Gespeichert. Es fehlen Pflichtangaben: km-Stand am Ende (letzte Zeile).');
    expect(p.root.querySelector('.alert-success')).toBeNull();
    expect(redRows(p)).toEqual([3]);

    await p.type(km(p, 3), '1900');
    await p.saveKey();
    const full = data(complete);
    full.report.legs[0].times[0].km = 1000;
    full.report.legs[0].times[3].km = 1900;
    await p.answer('PUT', URL, full);
    expect(p.red()).toEqual([]);
    expect(p.root.querySelector('.alert-success')?.textContent).toContain('Gespeichert.');
    expect(p.root.querySelector('.alert-danger')).toBeNull();
    expect(p.text()).toContain('Rückerfassung abschließen');
  });

  it('während der Fahrt speichert man ohne Fehlermeldung zwischen', async () => {
    const p = await open(data({ saved: false, due: false }));
    await p.type(km(p, 0), '1000');
    await p.saveKey();
    await p.answer('PUT', URL, data({ due: false }));
    expect(p.red()).toEqual([]);
    expect(p.text()).toContain('Gespeichert.');
  });

  it('„Fehlende Pflichtfelder zeigen“ markiert und springt, auch beim zweiten Klick', async () => {
    const p = await open(data({ saved: false }));
    for (let i = 0; i < 2; i++) {
      await p.click('Fehlende Pflichtfelder zeigen');
      expect(redRows(p)).toEqual([0, 3]);
      expect(p.jumps()).toEqual(['km-Stand']);
    }
  });

  it('Leistung ohne Betrag ist rot, bar wie auf Rechnung: Der Betrag gehört in die Rechnung', async () => {
    const extra = { title: 'Sonderfahrt', quantity: null, place: null, amount: null, payment: 'bar' as const, tax_rate: 19 };
    const p = await open(data({ extras: [extra], missing: ['Betrag'], missing_fields: { 'extras.0.amount': 'Bitte den Betrag eintragen.' } }));
    expect(p.red()).toEqual(['amount_0']);

    await p.type('#payment_0', 'rechnung');

    expect(p.red()).toEqual(['amount_0']);
    expect(p.root.querySelector('label[for=amount_0]')!.textContent).toContain('*');
  });

  it('von zwei Grenzen die obere entfernt: rot bleibt das Feld der anderen', async () => {
    const border = (country: string, km_out: number | null) => ({ country, km_in: 100, km_out, source: 'fahrer' as const });
    const p = await open(data({ borders: [border('Österreich', 200), border('Italien', null)], missing: ['x'], missing_fields: { 'borders.1.km_out': 'Bitte eintragen.' } }));
    expect(p.red()).toEqual(['km_out_1']);

    await p.click('Grenzübertritt entfernen');

    expect(p.field('#country_0').value).toBe('Italien');
    expect(p.red()).toEqual(['km_out_0']);
  });

  it('Fehler des Servers steht am richtigen Feld, auch wenn darüber eine leere Zeile war', async () => {
    const p = await open(data({ ...complete, costs: [{ category: 'maut', amount: 5, receipt_no: null, travel_service: false, charge_customer: false }] }));
    await p.click('Land');
    await p.click('Land');
    await p.type('#km_in_1', '1200');
    await p.saveKey();
    await p.answer('PUT', URL, { message: 'Bitte bei jedem Grenzübertritt das Land angeben.', errors: { 'borders.0.country': ['Bitte bei jedem Grenzübertritt das Land angeben.'] } }, 422);
    expect(p.red()).toEqual(['country_1']);
    expect(p.field('#km_in_1').value).toBe('1200');
  });

  it('Kosten unterwegs: Weiterberechnen ist vorgewählt, bei Treibstoff nicht, eine leere Zeile wird nicht gespeichert', async () => {
    const p = await open(data(complete));
    const charged = (i: number) => p.root.querySelector<HTMLInputElement>(`#charge_${i}`)!.checked;
    for (let i = 0; i < 3; i++) await p.click('Kosten');
    await p.type('#cost_amount_0', '12');
    await p.type('#category_1', 'treibstoff');
    await p.type('#cost_amount_1', '80');
    expect([charged(0), charged(1), charged(2)]).toEqual([true, false, true]);
    await p.saveKey();
    const sent = await p.answer('PUT', URL, data(complete)) as { costs: { category: string; charge_customer: boolean }[] };
    expect(sent.costs.map((c) => [c.category, c.charge_customer])).toEqual([['maut', true], ['treibstoff', false]]);
  });

  it('Verwerfen stellt den gespeicherten Stand her', async () => {
    const p = await open(data(complete));
    await p.type(km(p, 0), '5');
    await p.click('Verwerfen');
    expect(km(p, 0).value).toBe('');
    expect(p.red()).toEqual([]);
  });

  it('abgeschlossen: alles gesperrt, keine Sterne an km-Feldern', async () => {
    const p = await open(data({ ...complete, editable: false }, { status: 'erledigt', number: 'FA-1' }));
    expect(km(p, 0).disabled).toBeTrue();
    expect(p.text()).toContain('Rückerfassung zurücknehmen');
  });
});
