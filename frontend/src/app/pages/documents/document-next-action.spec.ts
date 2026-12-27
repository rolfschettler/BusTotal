import { DraftSituation, draftStep } from './document-next-action';

describe('Nächster Schritt im Entwurf', () => {
  const at = (over: Partial<DraftSituation> = {}) => draftStep({ type: 'angebot', dirty: false, hasCustomer: true, canFinalize: true, outdatedJourney: null, ...over });

  it('führt vom Kunden über das Speichern zum Festschreiben', () => {
    expect(at({ hasCustomer: false, dirty: true }).action?.kind).toBe('customer');
    expect(at({ dirty: true }).action?.kind).toBe('save');
    expect(at().action?.kind).toBe('finalize');
    expect(at({ type: 'auftragsbestaetigung' }).text).toContain('entstehen die Fahrtaufträge');
  });

  it('sagt, wer festschreibt, wenn man es selbst nicht darf', () => {
    expect(at({ type: 'rechnung', canFinalize: false }).action).toBeUndefined();
    expect(at({ type: 'rechnung', canFinalize: false }).text).toContain('Buchhaltung');
  });

  it('schreibt keinen veralteten Entwurf fest', () => {
    expect(at({ outdatedJourney: 'j' }).action?.link).toEqual(['/reisen', 'j']);
  });
});
