import { completeSummary, drivenKm, drivenTotal, kmBetween, plannedText, plannedValue } from './trip-report';

describe('Rückerfassung', () => {
  it('rechnet die gefahrenen Kilometer aus erster und letzter Zeile', () => {
    expect(drivenKm([{ km: 1000 }, { km: null }, { km: 1560 }])).toBe(560);
    expect(drivenKm([{ km: 1000 }, { km: null }])).toBeNull();
    expect(drivenKm([{ km: 1000 }])).toBeNull();
    expect(drivenTotal([{ times: [{ km: 10 }, { km: 30 }] }, { times: [{ km: 35 }, { km: null }] }])).toBeNull();
    expect(kmBetween(200, 100)).toBeNull();
    expect(kmBetween(0, 0)).toBe(0);
  });

  it('stellt die geplante Zeit neben die tatsächliche', () => {
    const planned = { 'Ende am Betriebshof': '10.05.2027 18:30' };
    expect(plannedText(planned, 'Ende am Betriebshof', '2027-05-10')).toBe('geplant 18:30');
    expect(plannedText(planned, 'Ende am Betriebshof', '2027-05-11')).toBe('geplant 10.05.2027 18:30');
    expect(plannedText(planned, 'Ankunft Ziel', '2027-05-10')).toBe('');
    expect(plannedValue(planned, 'Ende am Betriebshof')).toEqual({ date: '2027-05-10', time: '18:30' });
    expect(plannedValue(planned, 'Ankunft Ziel')).toBeNull();
  });

  it('fasst vor „Fahrt erledigt“ die Angaben zusammen', () => {
    const report = {
      actual_passengers: '42', report_notes: null, borders: [], extras: [], costs: [],
      // Zwischen den Strecken fährt der Bus 5 km ohne Auftrag
      legs: [{ times: [{ km: 10 }, { km: 30 }] }, { times: [{ km: 35 }, { km: 65 }] }],
    };
    expect(completeSummary(report, false)).toContain('Gefahren: 50 km');
    expect(completeSummary(report, false)).toContain('bekommt jetzt seine Nummer');
    expect(completeSummary(report, true)).not.toContain('Nummer');
    expect(completeSummary(report, true)).not.toContain('nicht auf die Rechnung');
    const cost = { category: 'parken', amount: 30, receipt_no: null, travel_service: false, charge_customer: false };
    expect(completeSummary({ ...report, costs: [cost, { ...cost, charge_customer: true }] }, true)).toContain('1 Kostenposten kommt nicht auf die Rechnung');
  });
});
