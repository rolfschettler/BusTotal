import { Component } from '@angular/core';
import { Page } from '../../testing/page';
import { DocumentPaymentsComponent } from './document-payments.component';

@Component({ imports: [DocumentPaymentsComponent], template: '<app-document-payments documentId="d1" [canBook]="true" />' })
class HostComponent {}

const open = (summary: object) => Page.open(HostComponent, { answers: { '/api/documents/d1/payments': {
  payments: [], methods: [{ value: 'ueberweisung', label: 'Überweisung' }], kinds: [{ value: 'eingang', label: 'Zahlungseingang' }, { value: 'rueckzahlung', label: 'Rückzahlung' }],
  summary: { payable: '600.00', paid: '0.00', open: '600.00', credit: '0.00', state: 'offen', overdue: false, settled_by: null, ...summary },
} } });
const kinds = (p: Page<HostComponent>) => Array.from((p.field('#pay_kind') as HTMLSelectElement).options).map((o) => o.text);

describe('Zahlungen: nur buchen, was möglich ist', () => {
  it('nichts bezahlt: nur der Eingang, mit dem offenen Betrag', async () => {
    const p = await open({});
    await p.click('Zahlung erfassen');
    expect(kinds(p)).toEqual(['Zahlungseingang']);
    expect(p.field('#pay_amount').value).toBe('600');
    await p.click('Zahlung speichern');
    expect(await p.answer('POST', '/api/documents/d1/payments', {})).toEqual(jasmine.objectContaining({ kind: 'eingang', amount: 600 }));
  });

  it('teilweise bezahlt: beides', async () => {
    const p = await open({ paid: '200.00', open: '400.00', state: 'teilweise' });
    await p.click('Zahlung erfassen');
    expect(kinds(p)).toEqual(['Zahlungseingang', 'Rückzahlung']);
    await p.type('#pay_kind', 'rueckzahlung');
    expect(p.field('#pay_amount').value).toBe('200');
  });

  it('ganz bezahlt: nur noch die Rückzahlung', async () => {
    const p = await open({ paid: '600.00', open: '0.00', state: 'bezahlt' });
    await p.click('Rückzahlung erfassen');
    expect(kinds(p)).toEqual(['Rückzahlung']);
    await p.click('Rückzahlung speichern');
    expect((await p.answer('POST', '/api/documents/d1/payments', {})).kind).toBe('rueckzahlung');
  });

  it('storniert mit Geld: nennt den Betrag und führt zur Rückzahlung', async () => {
    const p = await open({ paid: '600.00', open: '0.00', state: 'storniert' });
    expect(p.text()).toMatch(/Zurückzuzahlen 600,00/);
    expect(p.root.querySelector('.btn-primary')!.textContent).toContain('Rückzahlung erfassen');
    await p.click('Rückzahlung erfassen');
    expect(p.field('#pay_amount').value).toBe('600');
  });

  it('storniert: ohne Geld gibt es nichts zu buchen, sonst die Rückzahlung', async () => {
    const p = await open({ open: '0.00', state: 'storniert' });
    expect(p.text()).toContain('Storniert');
    expect(p.text()).not.toContain('ahlung erfassen');
  });

  it('Guthaben: Rückzahlung mit dem Betrag vorbelegt', async () => {
    const p = await open({ payable: '-50.00', open: '0.00', credit: '50.00', state: 'guthaben' });
    await p.click('Rückzahlung erfassen');
    expect(p.field('#pay_amount').value).toBe('50');
  });
});
