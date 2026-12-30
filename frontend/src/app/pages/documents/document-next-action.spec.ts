import { DraftSituation, draftStep } from './document-next-action';

describe('Nächster Schritt im Entwurf', () => {
  const at = (over: Partial<DraftSituation> = {}) => draftStep({ type: 'angebot', dirty: false, hasCustomer: true, canFinalize: true, outdatedJourney: null, noPrice: false, ...over });

  it('führt vom Kunden über das Speichern zum Festschreiben', () => {
    expect(at({ hasCustomer: false, dirty: true }).action?.kind).toBe('customer');
    expect(at({ dirty: true }).action?.kind).toBe('save');
    expect(at().action?.kind).toBe('finalize');
    expect(at({ type: 'auftragsbestaetigung' }).text).toContain('entstehen die Fahrtaufträge');
  });

  it('fordert nach „Stornieren und neu“ zum Ändern auf', () => {
    const step = at({ type: 'auftragsbestaetigung', restarted: true });
    expect(step.text).toContain('Ändern Sie, was anders werden soll');
    expect(step.action?.kind).toBe('finalize');
  });

  it('sagt, wer festschreibt, wenn man es selbst nicht darf', () => {
    expect(at({ type: 'rechnung', canFinalize: false }).action).toBeUndefined();
    expect(at({ type: 'rechnung', canFinalize: false }).text).toContain('Buchhaltung');
  });

  it('führt ohne Preis zuerst zum Preis', () => {
    expect(at({ noPrice: true }).action?.kind).toBe('price');
    expect(at({ noPrice: true, dirty: true }).action?.kind).toBe('save');
  });

  it('schreibt keinen veralteten Entwurf fest', () => {
    expect(at({ outdatedJourney: 'j' }).action?.link).toEqual(['/reisen', 'j']);
  });
});
