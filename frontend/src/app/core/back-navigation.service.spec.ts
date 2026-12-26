import { TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { BackNavigation } from './back-navigation.service';

describe('BackNavigation', () => {
  function setup(...urls: string[]) {
    TestBed.configureTestingModule({ providers: [provideRouter([])] });
    const back = TestBed.inject(BackNavigation);
    const go = spyOn(TestBed.inject(Router), 'navigateByUrl').and.returnValue(Promise.resolve(true));
    urls.forEach((u) => back.visit(u));
    return { back, target: () => go.calls.mostRecent().args[0] };
  }

  it('führt von dort zurück, wo man herkam', () => {
    const { back, target } = setup('/reisen/j1', '/belege/b1');
    void back.back('/belege');
    expect(target()).toBe('/reisen/j1');
  });

  it('ohne bekannten Weg gilt die Liste', () => {
    const { back, target } = setup('/belege/b1');
    void back.back('/belege');
    expect(target()).toBe('/belege');
  });

  it('nach dem Zurückgehen geht es weiter rückwärts, nicht hin und her', () => {
    const { back, target } = setup('/reisen', '/reisen/j1', '/belege/b1', '/reisen/j1');
    void back.back('/x');
    expect(target()).toBe('/reisen');
  });

  it('überspringt leere Anlege-Formulare', () => {
    const { back, target } = setup('/kunden?q=a', '/kunden/neu', '/kunden/k1');
    void back.back('/kunden');
    expect(target()).toBe('/kunden?q=a');
  });

  it('von der Reise nie zurück in ihre Streckenplanung, sondern zur Liste', () => {
    const { back, target } = setup('/reisen', '/reisen/neu', '/streckenplanung?journey=j1&kind=hinfahrt', '/reisen/j1');
    void back.back('/reisen');
    expect(target()).toBe('/reisen');
  });

  it('kennt man nur die Streckenplanung der Reise, gilt die Liste', () => {
    const { back, target } = setup('/streckenplanung?kind=vor_ort&journey=j1', '/reisen/j1');
    void back.back('/reisen');
    expect(target()).toBe('/reisen');
  });

  it('die freie Streckenplanung bleibt ein Rückweg', () => {
    const { back, target } = setup('/streckenplanung?trip=t1', '/belege/b1');
    void back.back('/belege');
    expect(target()).toBe('/streckenplanung?trip=t1');
  });

  it('geänderte Angaben in der Adresse sind keine neue Seite', () => {
    const { back, target } = setup('/reisen/j1', '/belege/b1', '/belege/b1?tab=2');
    void back.back('/belege');
    expect(target()).toBe('/reisen/j1');
  });
});
