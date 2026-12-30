import { journeyLine } from './journey-line';

type Data = Parameters<typeof journeyLine>[0];

describe('Linienplan der Reise', () => {
  const doc = (type: string, over: object = {}) => ({ type, status: 'festgeschrieben', cancelled: false, ...over });
  const states = (over: object) =>
    journeyLine({ sections: [], documents: [], trip_order_list: [], state: 'laufend', ...over } as unknown as Data).map((s) => s.state);

  it('beginnt bei der Planung', () => {
    expect(states({})).toEqual(['current', 'open', 'open', 'open', 'open', 'open', 'open']);
  });

  it('trennt vor und nach der Fahrt', () => {
    const line = journeyLine({ sections: [], documents: [], trip_order_list: [], state: 'laufend' } as unknown as Data);
    expect(line.filter((s) => s.phase === 'Vor der Fahrt').map((s) => s.label)).toEqual(['Planung', 'Angebot', 'Auftrag', 'Fahrtauftrag']);
    expect(line.filter((s) => s.phase === 'Nach der Fahrt').map((s) => s.label)).toEqual(['Rückerfassung', 'Rechnung', 'Bezahlt']);
  });

  it('rückt mit festgeschriebenen Belegen weiter, Entwürfe und Stornos zählen nicht', () => {
    const sections = [{}];
    expect(states({ sections, documents: [doc('angebot', { status: 'entwurf' })] })).toEqual(['done', 'current', 'open', 'open', 'open', 'open', 'open']);
    expect(states({ sections, documents: [doc('angebot'), doc('auftragsbestaetigung', { cancelled: true })] })).toEqual(['done', 'done', 'current', 'open', 'open', 'open', 'open']);
  });

  it('steht beim Auftrag, solange der neue Auftrag nach „Stornieren und neu“ ein Entwurf ist', () => {
    const documents = [doc('auftragsbestaetigung', { cancelled: true }), doc('auftragsbestaetigung', { status: 'entwurf' })];
    expect(states({ sections: [{}], documents }).indexOf('current')).toBe(2);
  });

  it('steht beim Fahrtauftrag, bis jeder Fahrer seinen Auftrag hat', () => {
    const at = (...status: string[]) => states({ documents: [doc('auftragsbestaetigung')], trip_order_list: status.map((s) => ({ status: s, cancelled_at: null })) }).indexOf('current');
    expect([at('entwurf', 'entwurf'), at('disponiert', 'ausgegeben'), at('ausgegeben', 'ausgegeben')]).toEqual([3, 3, 4]);
  });

  it('wartet auf alle Fahrten und lässt abgesagte weg', () => {
    const documents = [doc('auftragsbestaetigung')];
    const open = [{ status: 'erledigt', cancelled_at: null }, { status: 'ausgegeben', cancelled_at: null }];
    expect(states({ documents, trip_order_list: open })[4]).toBe('current');
    const finished = [{ status: 'erledigt', cancelled_at: null }, { status: 'entwurf', cancelled_at: '2026-11-01' }];
    expect(states({ documents, trip_order_list: finished })).toEqual(['done', 'done', 'done', 'done', 'done', 'current', 'open']);
  });

  it('trennt Rechnung und Zahlung', () => {
    const at = (state: string) => states({ documents: [doc('rechnung', { payment_state: state })] }).slice(5);
    expect([at('offen'), at('bezahlt')]).toEqual([['done', 'current'], ['done', 'done']]);
    // Abgelehntes Angebot: erledigt, aber nicht bezahlt
    expect(states({ documents: [doc('angebot')], state: 'abgeschlossen' })).toEqual(['done', 'done', 'open', 'open', 'open', 'open', 'open']);
  });

  it('zeigt bei einer abgesagten Reise keine aktuelle Haltestelle', () => {
    expect(states({ sections: [{}], state: 'abgesagt' })).toEqual(['done', 'open', 'open', 'open', 'open', 'open', 'open']);
  });
});
