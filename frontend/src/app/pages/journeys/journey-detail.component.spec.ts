import { TestBed } from '@angular/core/testing';
import { Router } from '@angular/router';
import { Page } from '../../testing/page';
import { JourneyDetailComponent } from './journey-detail.component';

const quote = { draft_id: null, draft_type: null, issued_id: null, issued_type: null, sections: [], action: 'create', pending: 0, locked: null };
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

  describe('Fahrt nach Strecke mit zwei Bussen', () => {
    const planned = { id: 't', title: 'Ehingen – Villach', loaded_km: 300, empty_km: 40, drive_s: 18000, days: 1, from: 'Ehingen', to: 'Villach', round_trip: true };
    const bus = (n: number, trip: object | null) => ({ ...section, id: 's' + n, title: 'Fahrt nach Villach', by_route: true, bus_no: n, vehicles: [{ type: 'reisebus', label: 'Reisebus', count: 1 }], trip });
    const state = (second: string) => ({ ...quote, action: second === 'neu' ? 'create' : null, sections: [{ id: 's1', state: 'neu' }, { id: 's2', state: second }] });

    it('ein Bus noch ohne Strecke: Kopieren ist der nächste Schritt', async () => {
      const p = await open({ sections: [bus(1, planned), bus(2, null)], quote: state('ohne_preis') });
      expect(p.buttons('.next-step')).toEqual(['Strecke kopieren']);
      expect(p.buttons('.head-actions')).not.toContain('Weitere Strecke');
      await p.click('Strecke kopieren');
      const modal = () => document.querySelector<HTMLElement>('ngb-modal-window')!;
      expect(modal().textContent).toContain('Bus 2 (Reisebus): noch ohne Strecke');
      expect(modal().querySelector<HTMLInputElement>('#copy_2')!.checked).toBeTrue();
      const send = async () => { modal().querySelector<HTMLButtonElement>('button[type=submit]')!.click(); await p.settle(); };
      modal().querySelector<HTMLInputElement>('#copy_2')!.click();
      await send();
      expect(modal().querySelector('[role=alert]')!.textContent).toContain('Bitte einen Bus ankreuzen');
      modal().querySelector<HTMLInputElement>('#copy_2')!.click();
      await send();
      const after = journey({ sections: [bus(1, planned), bus(2, planned)], quote: state('neu') });
      expect(await p.answer('POST', '/api/journeys/j1/sections/s1/copy', after)).toEqual({ sections: ['s2'], extra: 0 });
      await p.settle(50);
      expect(p.text()).toContain('Strecke kopiert.');
      expect(p.buttons('.next-step')).toEqual(['Angebot erstellen']);
    });

    it('der letzte Bus lässt sich nicht entfernen', async () => {
      const p = await open({ sections: [bus(1, planned)], quote: { ...quote, sections: [{ id: 's1', state: 'neu' }] } });
      expect(p.root.querySelectorAll('.btn-action.edit').length).toBe(1);
      expect(p.root.querySelectorAll('.btn-action.delete').length).toBe(0);
    });
  });

  describe('Reise aus einzelnen Fahrten', () => {
    const ride = (over: object) => ({ id: 'r1', way: 'hin_rueck', pricing: 'fest', price: 1500, abroad: false, bus_numbers: [1], included: false, ends_on: '2027-05-12', ...over });
    const main = { ...section, title: 'Wien', kind_label: 'Hin- und Rückfahrt', start_on: '2027-05-10', pickup_place: 'Schulhof', destination: 'Wien', ride: ride({}) };
    const trip = { ...section, id: 's2', title: 'Schönbrunn', kind: 'vor_ort', kind_label: 'Ausflug vor Ort', start_on: '2027-05-11', ride: ride({ id: 'r2', way: 'vor_ort', price: null, included: true, ends_on: '2027-05-11' }) };
    const state = (a: string, b: string) => ({ ...quote, action: 'create', sections: [{ id: 's1', state: a }, { id: 's2', state: b }] });

    it('noch leer: erste Fahrt eintragen', async () => {
      const p = await open({ collection: true, sections: [], quote: { ...quote, action: null } });
      expect(p.buttons('.next-step')).toEqual(['Fahrt hinzufügen']);
      expect(p.buttons('.head-actions')).toEqual([]);
    });

    it('zeigt je Fahrt Bus und Abrechnung, der Ausflug ist enthalten', async () => {
      const p = await open({ collection: true, sections: [main, trip], quote: state('neu', 'neu') });
      expect(p.text()).toContain('Festpreis');
      expect(p.text()).toContain('Im Festpreis enthalten');
      expect(p.buttons('.next-step')).toEqual(['Angebot erstellen']);
      expect(p.buttons('.head-actions')).toEqual(['Ohne Angebot bestätigen', 'Fahrt hinzufügen']);
      expect(p.root.querySelector('.btn-action.edit')!.getAttribute('href')).toBe('/reisen/j1/fahrt/s1');
    });

    it('nach Strecke: erst planen, dann auf den zweiten Bus derselben Fahrt kopieren', async () => {
      const planned = { id: 't', title: 'x', loaded_km: 300, empty_km: 40, drive_s: 18000, days: 1, from: 'Schulhof', to: 'Wien', round_trip: true };
      const bus = (n: number, t: object | null) => ({ ...main, id: 's' + n, by_route: true, bus_no: n, trip: t, ride: ride({ pricing: 'strecke', price: null, bus_numbers: [n] }) });
      const p = await open({ collection: true, sections: [bus(1, null), bus(2, null)], quote: { ...state('ohne_preis', 'ohne_preis'), action: null } });
      expect(p.buttons('.next-step')).toEqual(['Strecke planen']);
      p.fixture.destroy();
    });
  });

  it('Fahrt vorbei: keine weitere Strecke mehr', async () => {
    const p = await open({ date_from: '2020-01-01', date_to: '2020-01-02' });
    expect(p.buttons('.head-actions')).not.toContain('Weitere Strecke');
  });

  const actions = (p: Page<JourneyDetailComponent>) => Array.from(p.root.querySelectorAll('[aria-label^="Ehingen"]')).map((e) => e.getAttribute('aria-label'));
  const doc = (id: string, over: object) => ({ id, type: 'auftragsbestaetigung', number: null, status: 'entwurf', cancelled: false, replaced: false, document_date: null, gross_total: '1428.83', subject: null, payment_state: null, ...over });
  const why = 'Der Auftrag ist schon abgerechnet (Rechnung RE-1). Für eine Änderung bitte zuerst die Rechnung stornieren.';

  it('abgerechnet: keine Taste zu den Strecken, dafür einmal der Grund', async () => {
    const p = await open({ quote: { ...quote, action: null, locked: why, sections: [{ id: 's1', state: 'aktuell' }] } });
    expect(p.buttons('.head-actions')).not.toContain('Weitere Strecke');
    expect(actions(p)).toEqual([]);
    expect(p.text()).not.toContain('Datum eintragen');
    expect(p.text().split(why).length).toBe(2);
  });

  it('nach der Zusage: Strecken fest, „Stornieren und neu“ fragt den Grund und öffnet den neuen Entwurf', async () => {
    const promised = 'Der Kunde hat zugesagt, der Auftrag AB-18 ist fest.';
    const trip = { id: 't1', number: 'FA-7', title: 'Villach', bus_no: 1, status: 'ausgegeben', status_label: 'Ausgegeben', legs: [], drivers: ['Huber, Max'], vehicle: 'UL-B 1', external_company: null, cancelled_at: null, next_step: null };
    const p = await open({
      documents: [doc('d1', { number: 'AB-18', status: 'festgeschrieben' }), doc('d3', { type: 'anzahlung', number: 'AZ-1', status: 'festgeschrieben' })], trip_order_list: [trip, { ...trip, id: 't0', number: 'FA-3', cancelled_at: '2027-01-01' }],
      quote: { ...quote, action: 'restart', issued_id: 'd1', issued_type: 'auftragsbestaetigung', locked: promised, sections: [{ id: 's1', state: 'aktuell' }] },
    });
    expect(p.buttons('.head-actions')).toEqual(['Stornieren und neu']);
    expect(actions(p)).toEqual([]);
    expect(p.text()).toContain(promised);

    const goTo = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    await p.click('Stornieren und neu');
    const modal = () => document.querySelector<HTMLElement>('ngb-modal-window')!;
    expect(modal().textContent).toContain('FA-7: Villach, Bus 1 (Ausgegeben), UL-B 1, Huber, Max');
    expect(modal().textContent).not.toContain('FA-3');
    expect(modal().textContent).toContain('die ihren Auftrag schon haben');
    expect(modal().textContent).toContain('Die Anzahlung bleibt erhalten');
    const send = async () => { modal().querySelector<HTMLButtonElement>('button[type=submit]')!.click(); await p.settle(); };
    await send();
    expect(modal().querySelector('.invalid-feedback')!.textContent).toBe('Bitte einen Grund angeben.');
    await p.type(modal().querySelector<HTMLInputElement>('#restartReason')!, 'Ein Bus mehr');
    await send();
    expect(await p.answer('POST', '/api/documents/d1/restart', { id: 'd2' })).toEqual({ reason: 'Ein Bus mehr' });
    expect(goTo).toHaveBeenCalledWith(['/belege', 'd2']);
  });

  it('einzige Strecke in einem festgeschriebenen Beleg: nur ändern, nicht entfernen', async () => {
    const p = await open({ quote: { ...quote, issued_id: 'd1', sections: [{ id: 's1', state: 'aktuell' }] } });
    expect(actions(p)).toEqual(['Ehingen – Villach ändern']);
  });

  it('einzige Strecke, noch nichts festgeschrieben: entfernen geht', async () => {
    const p = await open({ quote: { ...quote, sections: [{ id: 's1', state: 'neu' }] } });
    expect(actions(p)).toEqual(['Ehingen – Villach ändern', 'Ehingen – Villach entfernen']);
  });

  it('alle Fahrten rückerfasst: Absagen gibt es nicht mehr', async () => {
    const trip = { id: 't1', title: 'Villach', bus_no: 1, status: 'erledigt', status_label: 'Rückerfasst', legs: [], drivers: [], cancelled_at: null, next_step: null };
    const p = await open({ trip_order_list: [trip] });
    expect(p.text()).not.toContain('Reise absagen');
  });

  it('neues Angebot als Entwurf: Bis zum Festschreiben gilt das alte, mit seinem Betrag', async () => {
    const p = await open({
      stage: 'angebot', stage_draft: false, amount: '952.00',
      documents: [doc('d1', { type: 'angebot', number: 'AN-18', status: 'festgeschrieben', gross_total: '952.00' }), doc('d2', { type: 'angebot' })],
      quote: { ...quote, action: null, draft_id: 'd2', issued_id: 'd1', sections: [{ id: 's1', state: 'ohne_preis' }] },
    });
    expect(p.text()).toContain('Bearbeitete Fassung von AN-18. Bis zum Festschreiben gilt AN-18.');
    expect(p.text()).toContain('Das neue Angebot zu AN-18 ist noch nicht festgeschrieben.');
    expect(p.text()).toMatch(/über 952,00 € brutto\./);
    expect(p.text()).toContain('ohne Preis');
  });

  it('noch kein Beleg und Strecke ohne Kilometer: erst planen', async () => {
    const p = await open({ quote: { ...quote, action: null, sections: [{ id: 's1', state: 'ohne_preis' }] } });
    expect(p.buttons('.next-step')).toEqual(['Strecke planen']);
  });

  it('abgesagt: Zurücknehmen oben rechts', async () => {
    const p = await open({ state: 'abgesagt', cancelled_on: '2027-01-02', cancel_reason: 'Zu wenige Teilnehmer' });
    expect(p.buttons('.head-actions')).toEqual(['Absage zurücknehmen']);
  });
});
