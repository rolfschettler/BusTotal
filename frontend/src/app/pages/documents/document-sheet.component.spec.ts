import { TestBed } from '@angular/core/testing';
import { provideRouter } from '@angular/router';
import { BusDocument } from '../../core/document.service';
import { DocumentSheetComponent } from './document-sheet.component';
import { lineGroupTitle } from './line-group';

function sheet(over: Partial<BusDocument> = {}): string {
  TestBed.configureTestingModule({ providers: [provideRouter([])] });
  const fixture = TestBed.createComponent(DocumentSheetComponent);
  fixture.componentRef.setInput('doc', {
    id: 'd1', type: 'auftragsbestaetigung', status: 'festgeschrieben', number: 'AB-1', subject: 'Fahrt nach Sylt',
    recipient: { name: 'Renate Weiß', street: 'Weg 1', postal_code: '20095', city: 'Hamburg', country: 'DE', customer_number: 'K-5' },
    seller: null, intro_text: null, footer_text: null, notes: null, document_date: '2026-10-08', service_date_from: '2026-11-15',
    service_date_to: null, payment_term_days: null, due_date: null, finalized_at: '2026-10-08T10:00:00Z', deductions: null,
    lines: [{ title: 'Busfahrt', description: null, quantity: '1.000', unit: 'Fahrt', unit_price: '3150.00', tax_rate: '19.00', tax_note: null }],
    ...over,
  } as BusDocument);
  fixture.detectChanges();
  return (fixture.nativeElement as HTMLElement).textContent!.replace(/\s+/g, ' ');
}

describe('Belegblatt', () => {
  it('zeigt Kunde, Reise, Betrag und Positionen mit Beträgen in Euro', () => {
    const text = sheet();
    for (const part of ['Renate Weiß', '15.11.2026', 'Tagesfahrt', 'Fahrt nach Sylt', '1 Fahrt', '3.150,00 €', '19 %', '3.748,50 €']) {
      expect(text).toContain(part);
    }
  });

  it('lässt Leeres weg', () => {
    const text = sheet();
    for (const part of ['Zahlungsziel', 'Fällig', 'Interne Notiz', 'Fahrtbeschreibung', 'Zu zahlen']) {
      expect(text).not.toContain(part);
    }
  });

  it('überschreibt Positionen je Strecke und Bus nur einmal', () => {
    const sections = [{ id: 's1', kind_label: 'Hinfahrt', title: 'Sylt', vehicles: [{ type: 'reisebus', label: 'Reisebus', count: 2 }] }] as never;
    const lines = [{ journey_section_id: 's1', vehicle_type: 'reisebus' }, { journey_section_id: 's1', vehicle_type: 'reisebus' }, {}];
    expect([0, 1, 2].map((i) => lineGroupTitle(sections, lines, i))).toEqual(['Hinfahrt: Sylt · 2 × Reisebus', null, 'Weitere Positionen']);
  });
});
