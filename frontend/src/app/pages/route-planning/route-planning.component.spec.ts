import { provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { TestBed } from '@angular/core/testing';
import { ActivatedRoute, convertToParamMap, provideRouter } from '@angular/router';
import { HttpTestingController } from '@angular/common/http/testing';
import { of } from 'rxjs';
import { ConfirmService } from '../../core/confirm.service';
import { Depot, DepotService } from '../../core/depot.service';
import { GeoHit, LocateResult, RouteResult, RouteService } from '../../core/route.service';
import { Trip } from '../../core/trip.service';
import { SectionEditData } from '../../core/journey.service';
import { RoutePlanningComponent } from './route-planning.component';

const trip = {
  id: 't1', title: 'Mietingen – Villach über Salzburg', trip_kind: 'gelegenheit', vehicle_type: 'reisebus', vehicle_count: 2, depot_id: null,
  return_to_depot: false, round_trip: false, loaded_km: 513, empty_km: 0, drive_s: 26700, elapsed_s: 29400, days: 1, updated_at: '',
  stops: [
    { position: 1, label: 'Mietingen, BW', dwell_minutes: 15, driver_free: false, place: { lat: 48.1, lon: 9.9 } },
    { position: 2, label: 'Schladming, ST', dwell_minutes: 30, driver_free: true, place: { lat: 47.4, lon: 13.7 } },
    { position: 3, label: 'Villach, KA', dwell_minutes: 0, driver_free: false, place: { lat: 46.6, lon: 13.8 } },
  ],
} as Trip;

function planner(): RoutePlanningComponent {
  TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
  const c = TestBed.createComponent(RoutePlanningComponent).componentInstance;
  (c as unknown as { applyTrip(t: Trip): void }).applyTrip(trip);
  return c;
}

describe('Streckenplanung: vorgewählter Betriebshof', () => {
  function choiceFor(query: Record<string, string>): string {
    TestBed.configureTestingModule({
      providers: [
        provideHttpClient(), provideHttpClientTesting(), provideRouter([]),
        { provide: ActivatedRoute, useValue: { snapshot: { queryParamMap: convertToParamMap(query) } } },
      ],
    });
    spyOn(TestBed.inject(DepotService), 'list').and.returnValue(of([{ id: 'd1', name: 'Hof', is_default: true, place: { lat: 48.2, lon: 9.9 } } as Depot]));
    const c = TestBed.createComponent(RoutePlanningComponent).componentInstance;
    c.ngOnInit();
    return c.depotChoice();
  }

  it('neue Planung: der Standard', () => expect(choiceFor({})).toBe('d1'));
});

describe('Streckenplanung: Strecke einer Reise ändern', () => {
  const data = {
    journey: { id: 'j1', title: 'Villach' }, id: 's1', kind: 'vor_ort', kind_label: 'Fahrt vor Ort', title: 'Ausflug', start_on: null, surcharge_percent: 0,
    vehicle_type: 'reisebus', date_to: null, by_route: { bus_no: 1, abroad: false }, figures: { loaded_km: 78.6, empty_km: 0, drive_s: 5640, days: 1 }, frozen_by: null,
    tour: { title: 'Ausflug', trip_kind: 'gelegenheit', loaded_km: 78.6, empty_km: 0, drive_s: 5640, elapsed_s: 5640, days: 1, round_trip: false, stops: [], legs: [] },
    plan: {
      depot_id: null, depot_other: null, return_to_depot: false, start_at: null, route: { legs: [], schedule: [] }, geometry: [],
      stops: [
        { label: 'Villach', lat: 46.6, lon: 13.8, dwell_minutes: 0, driver_free: false },
        { label: 'Kobarid', lat: 46.2, lon: 13.5, dwell_minutes: 0, driver_free: false },
      ],
      calculated: { loaded_km: 78.6, empty_km: 0, drive_s: 5640, days: 1 },
    },
  } as unknown as SectionEditData;

  function editor(d: SectionEditData = data): RoutePlanningComponent {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
    const c = TestBed.createComponent(RoutePlanningComponent).componentInstance;
    c.sectionId.set(d.id);
    (c as unknown as { applySection(d: SectionEditData): void }).applySection(d);
    return c;
  }

  it('öffnet mit Orten und Ergebnis, ohne etwas zu suchen oder zu berechnen', () => {
    const c = editor();

    expect(c.stops().map((s) => s.label)).toEqual(['Villach', 'Kobarid']);
    expect(c.pending().length).toBe(0);
    expect(c.needsCalc()).toBe(false);
    expect(c.depotChoice()).toBe('');
    expect(c.section()!.dirty()).toBe(false);
    TestBed.inject(HttpTestingController).expectNone(() => true);
  });

  it('Werte von Hand: Speichern schickt sie ohne neue Route', () => {
    const c = editor();
    c.section()!.setValue('loaded_km', 160);
    expect(c.section()!.hasHandValues()).toBe(true);

    void c.saveSection();

    const req = TestBed.inject(HttpTestingController).expectOne('/api/journeys/j1/sections/s1');
    expect(req.request.body.figures.loaded_km).toBe(160);
    expect(req.request.body.tour).toBeUndefined();
  });

  it('Route geändert: Vor dem Speichern wird gefragt, ohne Ja geht nichts hinaus', async () => {
    const c = editor();
    const ask = spyOn(TestBed.inject(ConfirmService), 'ask').and.returnValue(Promise.resolve(false));
    c.setText(c.end().key, 'Bovec');

    await c.saveSection();

    expect(ask).toHaveBeenCalledTimes(1);
    TestBed.inject(HttpTestingController).expectNone(() => true);
  });

  it('neue Berechnung: Handwerte bleiben oder werden ersetzt', () => {
    const edit = editor().section()!;
    edit.setValue('loaded_km', 160);
    const calculated = { loaded_km: 90, empty_km: 0, drive_s: 6000, days: 1 };

    edit.takeCalculation(calculated, true);
    expect(edit.figures().loaded_km).toBe(160);
    expect(edit.figures().drive_s).toBe(6000);

    edit.takeCalculation(calculated, false);
    expect(edit.figures()).toEqual(calculated);
    expect(edit.hasHandValues()).toBe(false);
  });

  it('Strecke ohne Route: die gespeicherten Werte gelten, Orte sind freiwillig', () => {
    const c = editor({ ...data, tour: null, plan: null });

    expect(c.section()!.hasRoute()).toBe(false);
    expect(c.section()!.figures().loaded_km).toBe(78.6);
    expect(c.section()!.problem()).toBeNull();
  });
});

describe('Streckenplanung: Strecke zum ersten Mal planen', () => {
  const unplanned = {
    journey: { id: 'j1', title: 'Villach' }, id: 's1', kind: 'hinfahrt', kind_label: 'Hinfahrt', title: 'Villach', start_on: '2026-12-25', date_to: '2026-12-27', surcharge_percent: 0,
    vehicle_type: 'reisebus', by_route: { bus_no: 1, abroad: false }, figures: { loaded_km: 0, empty_km: 0, drive_s: 0, days: 1 }, tour: null, plan: null, frozen_by: 'AB-1',
    one_way: false, pickup_place: 'Ehingen', destination: 'Villach',
  } as unknown as SectionEditData;

  function open(d: SectionEditData): RoutePlanningComponent {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
    const c = TestBed.createComponent(RoutePlanningComponent).componentInstance;
    c.sectionId.set(d.id);
    (c as unknown as { applySection(d: SectionEditData): void }).applySection(d);
    return c;
  }

  it('Hin- und Rückfahrt sind mit den vereinbarten Tagen vorbelegt, noch nichts ist geändert', () => {
    const c = open(unplanned);

    expect(c.roundTrip()).toBe(true);
    expect([c.returnDate(), c.returnTime()]).toEqual(['2026-12-27', '']);
    expect(c.directions().map((d) => `${d.from} – ${d.to}`)).toEqual(['Ehingen – Villach', 'Villach – Ehingen']);
    expect(c.section()!.dirty()).toBe(false);

    c.setRoundTrip(false);
    expect(c.returnDate()).toBe('');
  });

  it('trifft die eingetragene Abfahrt der Rückfahrt: Der Aufenthalt am Ziel ergibt sich, die Orte bleiben stehen', () => {
    const place = (label: string, lat: number) => ({ label, lat, lon: 10, dwell_minutes: 0, driver_free: false });
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting(), provideRouter([])] });
    const c = TestBed.createComponent(RoutePlanningComponent).componentInstance;
    c.depots.set([{ id: 'd1', name: 'Hof', is_default: true, place: { lat: 48.2, lon: 9.9 } } as Depot]);
    c.sectionId.set('s1');
    const planned = { ...unplanned,
      plan: { depot_id: 'd1', depot_other: null, from_depot: true, return_to_depot: false, start_at: null, route: null, geometry: [], stops: [place('Ehingen', 48), place('Villach', 46)], calculated: { loaded_km: 500, empty_km: 1, drive_s: 14700, days: 1 } },
    } as unknown as SectionEditData;
    (c as unknown as { applySection(d: SectionEditData): void }).applySection(planned);
    c.section()!.time.set('06:00');
    c.setReturn('time', '10:00');

    // Abfahrt 06:00, Anfahrt 5 Minuten, 4 Stunden nach Villach
    const answer = {
      start_at: '2026-12-25T05:00:00Z', geometry: [], warnings: [], order: [], optimized: false, loaded_distance_m: 1000000, empty_distance_m: 2000, drive_s: 29400, elapsed_s: 1, days: 2,
      legs: [{ from: { label: 'Hof' }, to: { label: 'Ehingen' }, empty: true }, { from: { label: 'Ehingen' }, to: { label: 'Villach' }, empty: false }, { from: { label: 'Villach' }, to: { label: 'Ehingen' }, empty: false }, { from: { label: 'Ehingen' }, to: { label: 'Hof' }, empty: true }],
      schedule: [{ type: 'drive', leg: 0, start_s: 0, duration_s: 300, day: 1 }, { type: 'drive', leg: 1, start_s: 300, duration_s: 14400, day: 1 }, { type: 'drive', leg: 2, start_s: 183600, duration_s: 14400, day: 3 }],
    };
    const http = TestBed.inject(HttpTestingController);
    const calc = () => http.expectOne((r) => r.url.includes('/routes/calculate'));
    c.calculate();
    calc().flush(answer);
    // 10:05 am Ziel, 27.12. 10:00 zurück: 47 Stunden 55 Minuten
    expect(c.end().dwell_minutes).toBe(47 * 60 + 55);
    const second = calc();
    expect(second.request.body.stops.map((s: { dwell_minutes: number }) => s.dwell_minutes)).toEqual([0, 2875, 0]);
    second.flush(answer);
    expect(c.stops().map((s) => s.label)).toEqual(['Ehingen', 'Villach', 'Ehingen']);
    expect(c.needsCalc()).toBe(false);
    expect(c.directions().map((d) => d.depart?.toISOString())).toEqual(['2026-12-25T05:05:00.000Z', '2026-12-27T08:00:00.000Z']);

    // Beides geleert: Bei einer Reise über mehrere Tage wird nicht gerechnet, sondern gefragt
    c.setReturn('date', '');
    c.setReturn('time', '');
    c.calculate();
    http.expectNone((r) => r.url.includes('/routes/calculate'));
    expect(c.returnProblem()).toBe('Bitte Tag und Abfahrt der Rückfahrt eintragen.');
    c.swap();
    expect(c.textOf(c.start())).toBe('Ehingen');
  });

  it('Rückfahrt vor der Ankunft: rot am Feld, das Ergebnis gilt nicht; ohne Uhrzeit wird nichts berechnet', () => {
    const c = open({ ...unplanned, plan: { stops: [{ label: 'A', lat: 1, lon: 1, dwell_minutes: 0, driver_free: false }, { label: 'B', lat: 2, lon: 2, dwell_minutes: 0, driver_free: false }] } } as unknown as SectionEditData);
    const http = TestBed.inject(HttpTestingController);
    c.section()!.time.set('08:00');
    c.setRoundTrip(true);
    c.changed();
    // Der letzte Reisetag steht schon da, die Uhrzeit fehlt
    expect([c.returnDate(), c.returnProblem()]).toEqual(['2026-12-27', '']);
    c.calculate();
    http.expectNone((r) => r.url.includes('/routes/calculate'));
    expect(c.returnProblem()).toContain('um wie viel Uhr');

    c.setReturn('date', '2026-12-25');
    c.setReturn('time', '09:00');
    c.calculate();
    http.expectOne((r) => r.url.includes('/routes/calculate')).flush({
      start_at: '2026-12-25T07:00:00Z', geometry: [], warnings: [], order: [], optimized: false, loaded_distance_m: 1, empty_distance_m: 0, drive_s: 28800, elapsed_s: 28800, days: 1,
      legs: [{ from: { label: 'A' }, to: { label: 'B' }, empty: false }, { from: { label: 'B' }, to: { label: 'A' }, empty: false }],
      schedule: [{ type: 'drive', leg: 0, start_s: 0, duration_s: 14400, day: 1 }, { type: 'drive', leg: 1, start_s: 14400, duration_s: 14400, day: 1 }],
    });
    expect(c.returnProblem()).toContain('12:00');
    expect(c.needsCalc()).toBe(true);
  });

  it('ein von Hand geänderter Aufenthalt gilt bei der nächsten Berechnung', () => {
    const c = open({ ...unplanned, date_to: null, plan: { stops: [{ label: 'A', lat: 1, lon: 1, dwell_minutes: 0, driver_free: false }, { label: 'B', lat: 2, lon: 2, dwell_minutes: 0, driver_free: false }] } } as unknown as SectionEditData);
    expect(c.stops()[1].dwell_minutes).toBe(0);
    c.setStay(c.end(), '1', 30);
    expect(c.stops()[1].dwell_minutes).toBe(90);
    expect([c.hoursOf(c.end()), c.minutesOf(c.end())]).toEqual([1, 30]);
    // Hin und zurück mit Abfahrt: Der Aufenthalt am Ziel ist ein Ergebnis, das Einsteigen bleibt eine Eingabe
    c.setRoundTrip(true);
    c.section()!.time.set('08:00');
    expect([c.staysUntilReturn(c.end()), c.staysUntilReturn(c.start())]).toEqual([true, false]);
    expect(c.stayTitle(c.start())).toBe('Zeit zum Einsteigen');
  });

  it('wer nur die Hinfahrt will, bekommt den Haken nicht wieder', () => {
    expect(open({ ...unplanned, one_way: true }).roundTrip()).toBe(false);
  });

  it('nur hin: Die leere Fahrt vom und zum Betriebshof ist vorgewählt', () => {
    const c = open({ ...unplanned, one_way: true });
    expect([c.roundTrip(), c.fromDepot(), c.returnToDepot()]).toEqual([false, true, true]);
  });

  it('Ausflug vor Ort: kein Betriebshof, der Bus ist schon dort', () => {
    expect(open({ ...unplanned, kind: 'vor_ort', one_way: true }).depotChoice()).toBe('');
  });

  it('Speichern ohne Fahrzeugtyp: Das Feld wird markiert, nichts geht hinaus', async () => {
    const c = open({ ...unplanned, vehicle_type: null });
    expect(c.section()!.errorOf('vehicle')).toBe('');   // vor dem ersten Versuch keine Markierung
    await c.saveSection();
    expect(c.section()!.errorOf('vehicle')).toContain('Fahrzeugtyp');
    TestBed.inject(HttpTestingController).expectNone((r) => r.method === 'PUT');
  });
});

describe('Streckenplanung: Halt einer geladenen Tour ändern', () => {
  it('eine geladene Tour hat alle Orte, nichts ist zu suchen', () => {
    const c = planner();

    expect(c.pending().length).toBe(0);
    expect(c.stops().map((s) => s.label)).toEqual(['Mietingen, BW', 'Schladming, ST', 'Villach, KA']);
  });

  it('anderer Text: der alte Ort gilt nicht mehr, der neue Text wird beim Berechnen gesucht', () => {
    const c = planner();
    const via = c.via()[0];

    c.setText(via.key, 'Schladming, AT');

    expect(c.pending().map((w) => w.key)).toEqual([via.key]);
    expect(c.stops().map((s) => s.label)).toEqual(['Mietingen, BW', 'Villach, KA']);
    expect(c.canStore()).toBe(true);   // der gesuchte Halt zählt mit
    expect(c.via()[0].dwell_minutes).toBe(30);   // Aufenthalt und „Fahrer frei“ bleiben erhalten
    expect(c.via()[0].driver_free).toBe(true);
  });

  it('gleicher Text (nur anders geschrieben): der Ort bleibt', () => {
    const c = planner();
    const via = c.via()[0];

    c.setText(via.key, '  schladming, st ');

    expect(c.pending().length).toBe(0);
    expect(c.stops().length).toBe(3);
  });

  it('der getippte Text ist der Name des Halts, vom Ortsdienst kommt nur die Lage', () => {
    const c = planner();
    spyOn(TestBed.inject(RouteService), 'locate').and.callFake((text: string) =>
      of<LocateResult>({ status: 'unique', place: { label: text.startsWith('Schl') ? 'Schladming, ST' : 'Villach, KA', lat: 47.4, lon: 13.7 } }),
    );

    c.setText(c.via()[0].key, 'Schladming, AT');
    c.setText(c.end().key, '  Villach,   AT ');
    c.calculate();

    expect(c.stops().map((s) => s.label)).toEqual(['Mietingen, BW', 'Schladming, AT', 'Villach, AT']);
    expect(c.stops()[1].lat).toBe(47.4);   // die Lage ist die des Ortsdienstes
    expect(c.usedFor(c.via()[0])).toBe('Schladming, ST');   // Hinweis unter dem Feld zur Kontrolle der Lage
  });

  it('anderen Ort aus der Trefferliste wählen: Name bleibt der getippte Text, die Lage kommt vom Treffer', () => {
    const c = planner();
    const via = c.via()[0];
    c.setText(via.key, 'Sattendorf, AT');

    c.choosePlace(via.key, { label: 'Sattendorf, Bodensdorf, KA, Österreich', lat: 46.66285, lon: 13.9161, postal_code: null, city: null, country: 'AUT' });

    const stop = c.stops()[1];
    expect(stop.label).toBe('Sattendorf, AT');
    expect(stop.lat).toBe(46.66285);
    expect(stop.lon).toBe(13.9161);
    expect(c.coordsOf(c.via()[0])).toEqual({ lat: 46.66285, lon: 13.9161 });
    expect(c.usedFor(c.via()[0])).toBe('Sattendorf, Bodensdorf');   // Hinweis, welcher Treffer gewählt wurde
    expect(c.pending().length).toBe(0);   // nichts mehr zu suchen
    expect(c.via()[0].dwell_minutes).toBe(30);   // Aufenthalt bleibt
  });

  it('mehrdeutiger Ort: keine Routenanfrage, die Treffer stehen am Feld, nach der Wahl wird gerechnet', () => {
    const c = planner();
    const http = TestBed.inject(HttpTestingController);
    const hits = [49.35, 54.1].map((lat): GeoHit => ({ label: `Neustadt ${lat}`, lat, lon: 8.1, postal_code: null, city: null, country: 'DEU' }));
    const located = spyOn(TestBed.inject(RouteService), 'locate').and.callFake((text: string) =>
      of<LocateResult>(text === 'Neustadt' ? { status: 'ambiguous', options: hits, message: 'Mehrere Orte passen.' } : { status: 'unique', place: { label: 'Ulm, BW', lat: 48.4, lon: 9.99 } }),
    );
    const via = c.via()[0].key;
    const end = c.end().key;
    c.setText(c.start().key, 'Ulm');
    c.setText(via, 'Neustadt');
    c.setText(end, 'Neustadt');

    c.calculate();

    http.expectNone('/api/routes/calculate');
    expect(c.calculating()).toBe(false);
    expect(c.error()).toBeNull();   // die Meldung steht nur am Feld
    expect(c.problemOf(c.via()[0])).toBe('Mehrere Orte passen.');
    expect(c.ambiguous()[via]?.choices).toEqual({ query: 'Neustadt', hits, focus: true });
    expect(c.ambiguous()[end]?.choices.focus).toBe(false);   // der Cursor steht nur im ersten Feld
    expect(c.usedFor(c.start())).toBe('Ulm, BW');   // der eindeutige Ort bleibt

    c.choosePlace(via, hits[0]);
    c.choosePlace(end, hits[1]);
    expect(c.problemOf(c.via()[0])).toBe('');
    located.calls.reset();
    c.calculate();

    expect(located).not.toHaveBeenCalled();
    const request = http.expectOne('/api/routes/calculate').request.body;
    expect(request.stops.map((s: { lat: number }) => s.lat)).toEqual([48.4, 49.35, 54.1]);
  });

  it('eine Auswahl von Hand bleibt in der Planung, der Browser merkt sie sich nicht', () => {
    localStorage.removeItem('bustotal.planung.orte.v3');
    const c = planner();
    c.setText(c.via()[0].key, 'Neustadt');
    c.choosePlace(c.via()[0].key, { label: 'Neustadt in Holstein, SH', lat: 54.1, lon: 10.8, postal_code: null, city: null, country: 'DEU' });

    expect(c.stops()[1].lat).toBe(54.1);
    expect(localStorage.getItem('bustotal.planung.orte.v3')).toBeNull();
  });

  it('„Anderer Ort“ beim Betriebshof mehrdeutig: ebenfalls keine Berechnung, sondern Treffer zur Wahl', () => {
    const c = planner();
    const hit: GeoHit = { label: 'Biberach an der Riß, BW, Deutschland', lat: 48.1, lon: 9.8, postal_code: null, city: null, country: 'DEU' };
    spyOn(TestBed.inject(RouteService), 'locate').and.returnValue(of<LocateResult>({ status: 'ambiguous', options: [hit], message: 'Mehrere Orte passen.' }));
    c.chooseDepot('other');
    c.setDepotText('Biberach');

    c.calculate();

    TestBed.inject(HttpTestingController).expectNone('/api/routes/calculate');
    expect(c.depotAmbiguous()?.choices.hits).toEqual([hit]);
    c.chooseDepotPlace(hit);
    expect(c.depotAmbiguous()).toBeNull();
    expect(c.depot()?.lat).toBe(48.1);
  });

  it('Seite verlassen: nur bei Ungespeichertem fragt ein Dialog nach, bei „Abbrechen“ bleibt man', async () => {
    const c = planner();
    expect(await c.canLeave()).toBe(true);   // frisch geladen, nichts verändert

    c.setText(c.via()[0].key, 'Radstadt');
    const ask = spyOn(TestBed.inject(ConfirmService), 'ask').and.returnValue(Promise.resolve(false));

    expect(await c.canLeave()).toBe(false);
    expect(ask).toHaveBeenCalledTimes(1);

    ask.and.returnValue(Promise.resolve(true));
    expect(await c.canLeave()).toBe(true);
  });

  it('Optimieren: Fällt die Zahl der Zwischenhalte unter zwei, wird das Kästchen zurückgesetzt', () => {
    const c = planner();
    c.addVia();
    expect(c.via().length).toBe(2);
    c.optimize.set(true);

    c.removeVia(1);

    expect(c.optimize()).toBe(false);
  });

  it('Tipp Optimieren: zählt Zwischenhalte mit Text, ein Klick hakt das Kästchen an und berechnet neu', () => {
    const c = planner();
    expect(c.viaCount()).toBe(1);
    c.addVia();
    expect(c.viaCount()).toBe(1);   // das neue Feld ist noch leer
    c.setText(c.via()[1].key, 'Radstadt');
    expect(c.viaCount()).toBe(2);

    const calculate = spyOn(c, 'calculate');
    c.optimizeNow();

    expect(c.optimize()).toBe(true);
    expect(calculate).toHaveBeenCalled();
  });

  it('Tipp Optimieren: nach dem Laden einer Tour nicht, erst nach einer Berechnung in dieser Sitzung', () => {
    const c = planner();
    expect(c.calculatedHere()).toBe(false);   // geladene Tour

    c.reset();
    expect(c.calculatedHere()).toBe(false);
  });

  it('Anfragen sparen: Ist das Ergebnis aktuell, löst Berechnen keine Anfrage aus', () => {
    const c = planner();
    const http = TestBed.inject(HttpTestingController);
    c.result.set({ legs: [], schedule: [], geometry: [] } as unknown as RouteResult);   // wie nach dem Laden einer Tour

    expect(c.needsCalc()).toBe(false);
    c.calculate();   // zum Beispiel Enter im Feld
    http.expectNone(() => true);
    expect(c.calculating()).toBe(false);

    c.setText(c.via()[0].key, 'Radstadt');   // jetzt hat sich etwas geändert
    expect(c.needsCalc()).toBe(true);
  });

  it('Rückfahrt zum Start mit Betriebshof: Der Bus fährt von dort weiter zum Betriebshof', () => {
    const c = planner();
    c.depot.set({ label: 'Betriebshof', lat: 48.2, lon: 9.9 });

    expect(c.returnsToDepot()).toBe(false);   // Tour endet am letzten Halt, kein Rückweg gewählt

    c.roundTrip.set(true);
    expect(c.returnsToDepot()).toBe(true);    // Nach → Von → Betriebshof
    expect(c.returnToDepot()).toBe(false);    // die eigene Wahl bleibt unberührt

    c.depot.set(null);
    expect(c.returnsToDepot()).toBe(false);   // ohne Betriebshof gibt es keinen Rückweg dorthin
  });

  it('Neu beginnen fragt nur bei Ungespeichertem nach', () => {
    const c = planner();
    expect(c.unsavedInput()).toBe(false);   // gerade geladen, nichts verändert

    c.setText(c.via()[0].key, 'Radstadt');
    expect(c.unsavedInput()).toBe(true);    // geladene Tour verändert

    c.reset();
    expect(c.unsavedInput()).toBe(false);   // leere Planung

    c.setText(c.start().key, 'Ulm');
    expect(c.unsavedInput()).toBe(true);    // neue, noch nicht gespeicherte Eingabe
  });

  it('Von und Nach verhalten sich genauso', () => {
    const c = planner();

    c.setText(c.start().key, 'Biberach');
    c.setText(c.end().key, 'Klagenfurt');

    expect(c.pending().length).toBe(2);
  });
});
