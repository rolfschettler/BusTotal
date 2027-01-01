import { TripOrder } from '../../core/trip-order.service';
import { issueSummary, missingAssignment, nextStepAction, nextStepText, reportAction } from './trip-order-steps';

describe('Ausflug mit dem Bus der Hin- und Rückfahrt', () => {
  const main_order = { id: 'h1', number: 'FA-1', title: 'Wien' };
  const base = { id: 'a1', status: 'ausgegeben' as const, number: 'FA-2', cancelled_at: null, voided: null, main_order };

  it('beim Fahrer: nichts mehr zu tun, auch keine Taste', () => {
    const next = { step: 'abwarten', label: null, text: 'Unterwegs', soon: false } as never;
    const a = nextStepAction({ ...base, date_from: '2099-01-01', next_step: next }, { dirty: false, readOnly: false })!;
    expect(a.text).toContain('hier ist nichts mehr zu tun');
    expect(a.label).toBeUndefined();
  });

  it('vorbei: nennt den Auftrag, in dem erfasst wird', () => {
    // Auch wenn er nie eingeteilt oder ausgegeben wurde
    for (const status of ['ausgegeben', 'disponiert', 'entwurf'] as const) {
      const text = nextStepAction({ ...base, status, date_from: '2020-01-01', next_step: null }, { dirty: false, readOnly: false })!.text;
      expect(text).toContain('im Fahrtauftrag „Wien“');
      expect(text).not.toContain('bezahlt');
    }
  });
});

describe('Ablauf des Fahrtauftrags', () => {
  const order = (over: Partial<TripOrder>) => ({
    status: 'disponiert', number: null, cancelled_at: null, legs: [], ...over,
  }) as TripOrder;

  it('nennt je Stand den nächsten Schritt', () => {
    expect(nextStepText(order({ status: 'entwurf' }))).toContain('speichern');
    expect(nextStepText(order({}))).toContain('erst aus');
    expect(nextStepText(order({ number: 'FA-2026-00001' }))).toContain('zurückgenommen');
    expect(nextStepText(order({ status: 'ausgegeben', number: 'FA-2026-00001' }))).toContain('Rückerfassung');
    expect(nextStepText(order({}), ['km-Stand am Ende (letzte Zeile)'])).toContain('Stern');
    expect(nextStepText(order({ cancelled_at: '2026-11-26T10:00:00Z' }))).toContain('findet nicht statt');
    expect(nextStepText(order({ cancelled_at: '2026-11-26T10:00:00Z', voided: { number: 'AB-1', reason: 'Anderer Tag' } }))).toContain('auf der Reise');
  });

  it('folgt dem Schritt, den der Server nennt, und speichert vorher', () => {
    const at = (step: string, label: string | null, over: Partial<TripOrder> = {}, dirty = false) =>
      nextStepAction(order({ next_step: { step, label, text: 'Grund', soon: false } as TripOrder['next_step'], ...over }), { dirty, readOnly: false });
    expect(at('einteilen', 'Disponieren', { missing_text: 'Noch einzutragen: Uhrzeiten.' })).toEqual(jasmine.objectContaining({ kind: 'plan', text: 'Noch einzutragen: Uhrzeiten.' }));
    expect(at('einteilen', 'Disponieren', { status: 'ausgegeben' })?.text).toContain('neu eingeteilt');
    expect(at('einteilen', 'Disponieren', {}, true)?.kind).toBe('save');
    expect(at('einteilen', 'Disponieren')?.hint).toContain('Bus und Fahrer');
    expect(at('einteilen', 'Uhrzeiten eintragen')?.hint).toContain('Ziel und Terminen');
    expect(at('ausgeben', 'An Fahrer ausgeben')?.kind).toBe('issue');
    // Uhrzeiten widersprechen der Reise: nicht „Alles geplant“
    expect(at('ausgeben', 'An Fahrer ausgeben', { warnings: [{ code: 'trip_times' }] as TripOrder['warnings'] })?.text).toBe('Grund.');
    expect(at('abwarten', null, { status: 'ausgegeben' })?.label).toBeUndefined();
    expect(at('informieren', 'Fahrtauftrag öffnen', { status: 'ausgegeben', changed_at: '2027-05-01' })).toEqual(jasmine.objectContaining({ kind: 'send', label: 'An Fahrer senden …' }));
    expect(at('abwarten', null, { status: 'ausgegeben', changed_at: '2027-05-01', external_company: 'Meier' })?.label).toBe('An Fremdunternehmer senden …');
    expect(at('erfassen', 'Rückerfassen')?.kind).toBe('report');
    expect(at('berechnen', 'Rechnung erstellen')?.kind).toBe('open');
    expect(at('einteilen', null)).toBeNull();
    expect(nextStepAction(order({}), { dirty: false, readOnly: true })).toBeNull();
    // Ohne Rückerfassung abgerechnet und bezahlt: sagen, dass sie freiwillig ist
    const paid = { status: 'ausgegeben', date_from: '2020-01-01', date_to: '2020-01-02', next_step: null } as Partial<TripOrder>;
    expect(nextStepAction(order(paid), { dirty: false, readOnly: false })?.text).toContain('freiwillig nachtragen');
    expect(nextStepAction(order({ ...paid, cancelled_at: '2020-01-01' }), { dirty: false, readOnly: true })).toBeNull();
  });

  it('sagt, ab wann die Rückerfassung geht, und öffnet sie ab dem ersten Fahrttag', () => {
    const wait = (report_open: boolean, over: Partial<TripOrder> = {}) => nextStepAction(
      order({ status: 'ausgegeben', next_step: { step: 'abwarten', label: null, text: 'x', soon: false, report_from: '2027-01-01', report_open }, ...over }), { dirty: false, readOnly: false })!;
    expect(wait(false).kind).toBe('wait');
    expect(wait(false).text).toContain('Ab dem 01.01.2027');
    expect(wait(false).later).toBe('Danach: Rückerfassung ab 01.01.2027');
    expect(wait(true).kind).toBe('report');
    expect(wait(true, { changed_at: '2027-01-01' }).kind).toBe('send');
  });

  it('weiß schon beim Tippen, was fehlt', () => {
    const empty = { vehicle_id: '', external_company: '', driver_id: '' };
    expect(missingAssignment({ ...empty, vehicle_id: 'v' })).toEqual({ vehicle: false, driver: true });
    expect(missingAssignment({ ...empty, external_company: 'Bus Huber' })).toEqual({ vehicle: false, driver: false });
  });

  it('führt auf der Rückerfassung vom Eintragen bis „erledigt“', () => {
    const state = { readOnly: false, dirty: false, missing: 2 };
    expect(reportAction(state)?.kind).toBe('fill');
    expect(reportAction({ ...state, dirty: true })?.kind).toBe('save');
    expect(reportAction({ ...state, missing: 0 })?.kind).toBe('complete');
    expect(reportAction({ ...state, readOnly: true })).toBeNull();
  });

  it('zeigt vor dem Ausgeben die Angaben zur Kontrolle', () => {
    const leg = (title: string, day: string) => ({ id: title, title, starts_at: `${day}T05:00:00Z`, ends_at: `${day}T15:00:00Z` }) as TripOrder['legs'][number];
    const text = issueSummary(order({ date_from: '2026-12-01', date_to: '2026-12-03', external_company: 'Bus Huber', legs: [leg('Hin', '2026-12-01'), leg('Zurück', '2026-12-03')] }));
    expect(text).toContain('Hin: 01.12.');
    expect(text).toContain('Zurück: 03.12.');
    expect(issueSummary(order({ legs: [leg('Hin', '2026-12-01')] }))).toContain('Einsatz: 01.12.');
    expect(text).toContain('Termin: 01.12.2026 – 03.12.2026');
    expect(text).toContain('Fremdunternehmer: Bus Huber');
    expect(text).toContain('bekommt eine Nummer');
    expect(issueSummary(order({ number: 'FA-2026-00001' }))).toContain('behält seine Nummer FA-2026-00001');
  });
});
