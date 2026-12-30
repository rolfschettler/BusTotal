import { Page } from '../../testing/page';
import { JourneyDetailComponent } from './journey-detail.component';

const quote = { draft_id: null, draft_type: null, issued_id: null, issued_type: null, sections: [], action: 'create', pending: 0, blocked: null, locked: null };
const section = { id: 's1', kind: 'hinfahrt', kind_label: 'Hinfahrt', title: 'Ehingen – Villach', start_on: null, surcharge_percent: 0, vehicles: [], trip: null };
const journey = (over: object = {}) => ({
  id: 'j1', title: 'Villach', state: 'laufend', date_from: null, date_to: null, customer: null, cancelled_on: null, cancel_reason: null,
  sections: [section], documents: [], trip_order_list: [], route_check: [], quote, ...over,
});
const open = (over: object = {}) => Page.open(JourneyDetailComponent, { id: 'j1', answers: { '/api/journeys/j1': journey(over) } });

describe('Tasten der Reise', () => {
  it('ohne Strecke: Die erste ist der nächste Schritt und steht nicht doppelt da', async () => {
    const p = await open({ sections: [], quote: { ...quote, action: null } });
    expect(p.buttons('.next-step')).toEqual(['Strecke hinzufügen']);
    expect(p.buttons('.head-actions')).toEqual([]);
  });

  it('in Planung: Angebot im Kasten, alles andere oben rechts', async () => {
    const p = await open();
    expect(p.buttons('.next-step')).toEqual(['Angebot erstellen']);
    expect(p.buttons('.head-actions')).toEqual(['Ohne Angebot bestätigen', 'Weitere Strecke']);
  });

  it('Fahrt vorbei: keine weitere Strecke mehr', async () => {
    const p = await open({ date_from: '2020-01-01', date_to: '2020-01-02' });
    expect(p.buttons('.head-actions')).not.toContain('Weitere Strecke');
  });

  const actions = (p: Page<JourneyDetailComponent>) => Array.from(p.root.querySelectorAll('[aria-label^="Ehingen"]')).map((e) => e.getAttribute('aria-label'));
  const why = 'Der Auftrag ist schon abgerechnet (Rechnung RE-1). Für eine Änderung bitte zuerst die Rechnung stornieren.';

  it('abgerechnet: keine Taste zu den Strecken, dafür einmal der Grund', async () => {
    const p = await open({ quote: { ...quote, action: null, locked: why, sections: [{ id: 's1', state: 'aktuell', editable: false }] } });
    expect(p.buttons('.head-actions')).not.toContain('Weitere Strecke');
    expect(actions(p)).toEqual([]);
    expect(p.text()).not.toContain('Datum eintragen');
    expect(p.text().split(why).length).toBe(2);
  });

  it('abgerechnet, Preis von Hand, Fahrt noch offen: Die Strecke lässt sich für den Fahrer noch planen', async () => {
    const p = await open({ quote: { ...quote, action: null, locked: why, sections: [{ id: 's1', state: 'von_hand', editable: true }] } });
    expect(actions(p)).toEqual(['Ehingen – Villach ändern']);
  });

  it('einzige Strecke in einem festgeschriebenen Beleg: nur ändern, nicht entfernen', async () => {
    const p = await open({ quote: { ...quote, issued_id: 'd1', sections: [{ id: 's1', state: 'aktuell', editable: true }] } });
    expect(actions(p)).toEqual(['Ehingen – Villach ändern']);
  });

  it('einzige Strecke, noch nichts festgeschrieben: entfernen geht', async () => {
    const p = await open({ quote: { ...quote, sections: [{ id: 's1', state: 'neu', editable: true }] } });
    expect(actions(p)).toEqual(['Ehingen – Villach ändern', 'Ehingen – Villach entfernen']);
  });

  it('alle Fahrten rückerfasst: Absagen gibt es nicht mehr', async () => {
    const trip = { id: 't1', title: 'Villach', bus_no: 1, status: 'erledigt', status_label: 'Rückerfasst', legs: [], drivers: [], cancelled_at: null, next_step: null };
    const p = await open({ trip_order_list: [trip] });
    expect(p.text()).not.toContain('Reise absagen');
  });

  it('geänderter Auftrag als Entwurf: Bis zum Festschreiben gilt der alte, mit seinem Betrag', async () => {
    const doc = (id: string, over: object) => ({ id, type: 'auftragsbestaetigung', number: null, status: 'entwurf', cancelled: false, replaced: false, document_date: null, gross_total: '1428.83', subject: null, payment_state: null, ...over });
    const p = await open({
      stage: 'auftragsbestaetigung', stage_draft: false, amount: '952.00',
      documents: [doc('d1', { number: 'AB-18', status: 'festgeschrieben', gross_total: '952.00' }), doc('d2', {})],
      quote: { ...quote, action: null, draft_id: 'd2', issued_id: 'd1', sections: [{ id: 's1', state: 'ohne_preis', editable: true }] },
    });
    expect(p.text()).toContain('Änderung zu AB-18. Bis zum Festschreiben gilt AB-18.');
    expect(p.text()).toContain('Die Änderung zu AB-18 ist noch nicht festgeschrieben.');
    expect(p.text()).toMatch(/Auftrag bestätigt über 952,00 € brutto\./);
    expect(p.text()).toContain('ohne Preis');
  });

  it('noch kein Beleg und Strecke ohne Kilometer: erst planen', async () => {
    const p = await open({ quote: { ...quote, action: null, sections: [{ id: 's1', state: 'ohne_preis', editable: true }] } });
    expect(p.buttons('.next-step')).toEqual(['Strecke planen']);
  });

  it('abgesagt: Zurücknehmen oben rechts', async () => {
    const p = await open({ state: 'abgesagt', cancelled_on: '2027-01-02', cancel_reason: 'Zu wenige Teilnehmer' });
    expect(p.buttons('.head-actions')).toEqual(['Absage zurücknehmen']);
  });
});
