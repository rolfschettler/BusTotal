import { provideHttpClient } from '@angular/common/http';
import { HttpTestingController, provideHttpClientTesting } from '@angular/common/http/testing';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { By } from '@angular/platform-browser';
import { GeoHit } from '../../core/route.service';
import { PlaceHitsComponent } from '../../shared/place-hits.component';
import { PlaceFieldComponent } from './place-field.component';

describe('PlaceFieldComponent: gefundener Ort', () => {
  let fixture: ComponentFixture<PlaceFieldComponent>;

  function show(text: string, note: string): PlaceFieldComponent {
    TestBed.configureTestingModule({ providers: [provideHttpClient(), provideHttpClientTesting()] });
    fixture = TestBed.createComponent(PlaceFieldComponent);
    fixture.componentRef.setInput('label', 'Von');
    fixture.componentRef.setInput('inputId', 'von');
    fixture.componentRef.setInput('text', text);
    fixture.componentRef.setInput('note', note);
    fixture.detectChanges();
    return fixture.componentInstance;
  }

  it('ein Treffer, der zur Eingabe passt, steht ruhig mit „Gefundener Ort“', () => {
    const c = show('Germanenstraße 4, 89250 Senden', 'Germanenstraße 4, Senden');
    expect(c.plausible()).toBe(true);
    const box = (fixture.nativeElement as HTMLElement).querySelector('[role="status"]')!;
    expect(box.textContent).toContain('Gefundener Ort: Germanenstraße 4, Senden');
    expect(box.textContent).not.toContain('Bitte prüfen');
  });

  it('ein Ratetreffer, der nicht zur Eingabe passt, warnt', () => {
    const c = show('Germanenstraße 4, 89250 Senden-Ay', 'Irrawaddy, Myanmar');
    expect(c.plausible()).toBe(false);
    const box = (fixture.nativeElement as HTMLElement).querySelector('[role="status"]')!;
    expect(box.textContent).toContain('Gefundener Ort: Irrawaddy, Myanmar');
    expect(box.textContent).toContain('Bitte prüfen');
    expect(box.className).toContain('bg-warning-subtle');
  });

  it('abweichende Schreibweise desselben Ortes gilt als passend', () => {
    expect(show('Ulm Hbf', 'Ulm Hauptbahnhof, Ulm').plausible()).toBe(true);
  });

  it('Ort mit Zusatz in der Eingabe gilt als passend', () => {
    expect(show('Sprungweg 11,Sattendorf,AT', 'Sattendorf, Bodensdorf').plausible()).toBe(true);
  });

  it('ohne gefundenen Ort gibt es keinen Hinweis', () => {
    show('Ulm', '');
    expect((fixture.nativeElement as HTMLElement).querySelector('[role="status"]')).toBeNull();
  });

  it('Enter ohne geltenden Ort zeigt die Treffer, statt zu berechnen', () => {
    const c = show('Regensburg Dom', '');
    const enter = jasmine.createSpy('enter');
    c.enter.subscribe(enter);

    c.onEnter(new KeyboardEvent('keydown', { key: 'Enter' }));
    TestBed.inject(HttpTestingController).expectOne((r) => r.url === '/api/geocode').flush({ data: [] });

    expect(c.open()).toBe(true);
    expect(enter).not.toHaveBeenCalled();
  });

  it('Enter mit geltendem Ort berechnet, ohne Anfrage an die Ortssuche', () => {
    const c = show('Regensburg Dom', '');
    fixture.componentRef.setInput('current', { lat: 49, lon: 12 });
    const enter = jasmine.createSpy('enter');
    c.enter.subscribe(enter);

    c.onEnter(new KeyboardEvent('keydown', { key: 'Enter' }));

    expect(enter).toHaveBeenCalled();
    TestBed.inject(HttpTestingController).expectNone(() => true);
  });

  it('mehrdeutig: Die Liste öffnet sich mit den geladenen Treffern, ohne Anfrage, und der Cursor steht im ersten', async () => {
    const c = show('Neustadt', '');
    document.body.appendChild(fixture.nativeElement);
    const hits = ['Neustadt an der Weinstraße, RP', 'Neustadt in Holstein, SH'].map((label, i): GeoHit => ({ label, lat: 49 + i, lon: 8, postal_code: null, city: null, country: 'DEU' }));
    const picked = jasmine.createSpy('pick');
    c.pick.subscribe(picked);

    fixture.componentRef.setInput('choices', { query: 'Neustadt', hits, focus: true });
    fixture.detectChanges();
    await fixture.whenStable();
    fixture.detectChanges();

    const options = (fixture.nativeElement as HTMLElement).querySelectorAll<HTMLElement>('[role="option"]');
    expect(options.length).toBe(2);
    expect(document.activeElement).toBe(options[0]);
    TestBed.inject(HttpTestingController).expectNone(() => true);

    options[1].click();
    fixture.detectChanges();
    expect(picked).toHaveBeenCalledOnceWith(hits[1]);
    expect(c.open()).toBe(false);
  });

  it('die Taste „Ort suchen“ ist erst ab zwei Zeichen wählbar', () => {
    show('U', '');
    const button = (fixture.nativeElement as HTMLElement).querySelector<HTMLButtonElement>('.place-search')!;
    expect(button.disabled).toBe(true);
    fixture.componentRef.setInput('text', 'Ulm');
    fixture.detectChanges();
    expect(button.disabled).toBe(false);
  });

  it('Anfragen sparen: Dieselbe Suche in der Trefferliste wird nur einmal angefragt', () => {
    const c = show('Sattendorf', 'Sattendorf, KA');
    const http = TestBed.inject(HttpTestingController);

    c.toggle();   // öffnen: eine Anfrage
    http.expectOne((r) => r.url === '/api/geocode').flush({ data: [] });
    c.toggle();   // schließen
    c.toggle();   // wieder öffnen, derselbe Text
    fixture.detectChanges();
    const list: PlaceHitsComponent = fixture.debugElement.query(By.directive(PlaceHitsComponent)).componentInstance;
    list.searchAgain();   // und „Suchen“ mit demselben Text
    http.expectNone(() => true);

    list.query.set('Sattendorf Bahnhof');
    list.searchAgain();   // anderer Suchtext: neue Anfrage
    http.expectOne((r) => r.url === '/api/geocode' && r.params.get('q') === 'Sattendorf Bahnhof').flush({ data: [] });
  });
});
