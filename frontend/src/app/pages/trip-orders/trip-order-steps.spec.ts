import { TripOrder } from '../../core/trip-order.service';
import { issueSummary, missingAssignment, nextStepAction, nextStepText, reportAction } from './trip-order-steps';

describe('Ablauf des Fahrtauftrags', () => {
  const order = (over: Partial<TripOrder>) => ({ status: 'disponiert', number: null, cancelled_at: null, ...over }) as TripOrder;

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
    expect(nextStepAction(order({ status: 'ausgegeben' }), state)?.kind).toBe('print');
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
    const text = issueSummary(order({ date_from: '2026-12-01', date_to: '2026-12-03', external_company: 'Bus Huber' }));
    expect(text).toContain('Termin: 01.12.2026 – 03.12.2026');
    expect(text).toContain('Fremdunternehmer: Bus Huber');
    expect(text).toContain('bekommt eine Nummer');
    expect(issueSummary(order({ number: 'FA-2026-00001' }))).toContain('behält seine Nummer FA-2026-00001');
  });
});
