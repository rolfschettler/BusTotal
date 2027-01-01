import { registerLocaleData } from '@angular/common';
import localeDe from '@angular/common/locales/de';
import { LOCALE_ID } from '@angular/core';
import { Page } from '../../testing/page';
import { MonthBillingComponent } from './month-billing.component';

registerLocaleData(localeDe);

const trip = (id: string, over = {}) => ({ id, date: '2026-12-01', shift: null, time: '05:30', title: 'Fahrt ' + id, number: null, vehicle: 'B-08', net: '180.00', extras: [], ...over });
const group = (id: string, name: string, month: string, trips: unknown[]) => ({ customer: { id, display_name: name, customer_number: 'K' }, month, net: '0.00', trips });
const groups = [
  group('c1', 'Autohaus', '2026-12', [trip('a')]),
  group('c2', 'Gymnasium', '2026-11', [trip('b')]),
  group('c2', 'Gymnasium', '2026-12', [
    trip('c', { extras: [{ title: 'Wartezeit', net: '71.43' }, { title: 'Parken', net: null }] }),
    trip('d', { title: 'Nachtschicht', date: '2027-01-01', shift: '2026-12-31', time: '00:10', net: '210.50' }),
  ]),
];
const open = (query = {}) => Page.open(MonthBillingComponent, { query, answers: { '/api/trip-orders/billing': groups }, providers: [{ provide: LOCALE_ID, useValue: 'de-DE' }] });
const shown = (p: Page<MonthBillingComponent>) => (p.field('#mGroup') as HTMLSelectElement).selectedOptions[0].text;

describe('Monatsrechnung', () => {
  it('öffnet den Kunden und Monat der angeklickten Fahrt, sonst den ersten', async () => {
    expect(shown(await open({ kunde: 'c2', monat: '2026-12' }))).toContain('Dezember 2026 · Gymnasium');
  });

  it('beginnt ohne Vorauswahl oder bei einer schon abgerechneten mit dem ersten', async () => {
    expect(shown(await open({ kunde: 'c9', monat: '2026-12' }))).toContain('Autohaus');
  });

  it('zeigt Zusatzleistungen an ihrer Fahrt und rechnet sie mit, abgehakt fallen sie mit weg', async () => {
    const p = await open({ kunde: 'c2', monat: '2026-12' });
    expect(p.text()).toMatch(/Fahrt c Wartezeit Parken B-08 180,00\s€ 71,43\s€ Betrag fehlt/);
    expect(p.field('#mTripc')).toBeTruthy();
    expect(p.root.querySelector('tfoot')!.textContent).toMatch(/461,93/);
    (p.field('#mTripc') as HTMLInputElement).click();
    await p.settle();
    expect(p.root.querySelector('tfoot')!.textContent).toMatch(/1 Fahrt ausgewählt, netto\s*210,50/);
    await p.click('Rechnung erstellen');
    expect(await p.answer('POST', '/api/trip-orders/billing', { id: 'r1' })).toEqual({ ids: ['d'] });
  });

  it('nennt bei einer Nachtschicht den Tag der Abfahrt beim Kunden und den Tag der Schicht', async () => {
    const p = await open({ kunde: 'c2', monat: '2026-12' });
    expect(p.text()).toMatch(/01\.01\.2027 Schicht vom 31\.12\.2026 00:10 Nachtschicht/);
  });
});
