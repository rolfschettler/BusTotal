import { TripOrder } from '../../core/trip-order.service';
import { issueSummary, missingAssignment, nextStepAction, nextStepText, reportAction } from './trip-order-steps';

describe('Ablauf des Fahrtauftrags', () => {
  const order = (over: Partial<TripOrder>) => ({
    status: 'disponiert', number: null, cancelled_at: null, starts_at_depot: true, ends_at_depot: true,
    labels: { start: 'Abfahrt Betriebshof', end: 'Rückkehr Betriebshof', start_place: '', end_place: '', missing: 'Abfahrt und Rückkehr am Betriebshof' }, ...over,
  }) as TripOrder;

  it('nennt je Stand den nächsten Schritt', () => {
    expect(nextStepText(order({ status: 'entwurf' }))).toContain('speichern');
    expect(nextStepText(order({}))).toContain('erst aus');
    expect(nextStepText(order({ number: 'FA-2026-00001' }))).toContain('zurückgenommen');
    expect(nextStepText(order({ status: 'ausgegeben', number: 'FA-2026-00001' }))).toContain('Drucken');
    expect(nextStepText(order({ cancelled_at: '2026-11-26T10:00:00Z' }))).toContain('findet nicht statt');
  });

  it('bietet je Lage genau die Taste für den nächsten Schritt an', () => {
    const state = { missing: [], dirty: false, canEdit: true, readOnly: false };
    const empty = { vehicle_id: '', external_company: '', driver_id: '' };
    expect(nextStepAction(order({ status: 'entwurf' }), { ...state, missing: missingAssignment(empty) })?.kind).toBe('vehicle');
    expect(nextStepAction(order({ status: 'entwurf' }), { ...state, missing: missingAssignment({ ...empty, vehicle_id: 'v' }), dirty: true })?.kind).toBe('driver');
    expect(missingAssignment({ ...empty, external_company: 'Bus Huber' })).toEqual([]);
    expect(nextStepAction(order({ status: 'entwurf' }), { ...state, dirty: true })?.kind).toBe('save');
    expect(nextStepAction(order({}), state)?.kind).toBe('issue');
    // Ohne Zeiten am Betriebshof geht es auch eingeteilt nicht weiter
    expect(nextStepAction(order({}), { ...state, missing: ['times'] })?.kind).toBe('times');
    expect(nextStepAction(order({ status: 'entwurf' }), { ...state, missing: ['times', 'driver'], dirty: true })?.kind).toBe('times');
    expect(nextStepAction(order({ status: 'ausgegeben' }), state)?.kind).toBe('print');
    // Bus und Fahrer nach dem Ausgeben herausgenommen: erst neu einteilen, dann drucken
    const revoked = nextStepAction(order({ status: 'ausgegeben' }), { ...state, missing: missingAssignment(empty) });
    expect(revoked?.kind).toBe('vehicle');
    expect(revoked?.text).toContain('neu eingeteilt');
    expect(nextStepAction(order({}), { ...state, canEdit: false, readOnly: true })).toBeNull();
    expect(nextStepAction(order({ status: 'erledigt' }), { ...state, readOnly: true })).toBeNull();
    expect(nextStepAction(order({ cancelled_at: '2026-11-26T10:00:00Z' }), state)).toBeNull();
  });

  it('führt auf der Rückerfassung vom Eintragen bis „erledigt“', () => {
    const state = { readOnly: false, dirty: false, missing: 2 };
    expect(reportAction(state)?.kind).toBe('fill');
    expect(reportAction({ ...state, dirty: true })?.kind).toBe('save');
    expect(reportAction({ ...state, missing: 0 })?.kind).toBe('complete');
    expect(reportAction({ ...state, readOnly: true })).toBeNull();
  });

  it('zeigt vor dem Ausgeben die Angaben zur Kontrolle', () => {
    const text = issueSummary(order({ date_from: '2026-12-01', date_to: '2026-12-03', external_company: 'Bus Huber', depot_departure_at: '2026-12-01T05:00:00Z' }));
    expect(text).toContain('Abfahrt Betriebshof: 01.12.');
    // Fahrt vor Ort: der Bus steht am Ziel, die Gäste steigen vor der Abfahrt ein
    const onSite = issueSummary(order({
      starts_at_depot: false, ends_at_depot: false, labels: { start: 'Abfahrt', end: 'Ende der Fahrt', start_place: '', end_place: '', missing: 'Abfahrt und Ende der Fahrt' },
      staging_at: '2026-12-31T08:00:00Z', depot_departure_at: '2026-12-31T08:30:00Z', depot_return_at: '2026-12-31T15:00:00Z',
    }));
    expect(onSite).not.toContain('Betriebshof');
    expect(onSite.indexOf('Bereitstellung')).toBeLessThan(onSite.indexOf('Abfahrt:'));
    expect(onSite).toContain('Ende der Fahrt: 31.12.');
    expect(text).toContain('Termin: 01.12.2026 – 03.12.2026');
    expect(text).toContain('Fremdunternehmer: Bus Huber');
    expect(text).toContain('bekommt eine Nummer');
    expect(issueSummary(order({ number: 'FA-2026-00001' }))).toContain('behält seine Nummer FA-2026-00001');
  });
});
