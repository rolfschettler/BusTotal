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

  it('abgesagt: Zurücknehmen oben rechts', async () => {
    const p = await open({ state: 'abgesagt', cancelled_on: '2027-01-02', cancel_reason: 'Zu wenige Teilnehmer' });
    expect(p.buttons('.head-actions')).toEqual(['Absage zurücknehmen']);
  });
});
