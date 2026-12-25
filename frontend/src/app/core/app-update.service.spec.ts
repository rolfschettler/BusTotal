import { DOCUMENT } from '@angular/common';
import { TestBed } from '@angular/core/testing';
import { NavigationEnd, NavigationError, Router } from '@angular/router';
import { Subject } from 'rxjs';
import { AppUpdate, PAGE_LOADER } from './app-update.service';

describe('AppUpdate', () => {
  let meta: HTMLMetaElement;
  beforeEach(() => sessionStorage.removeItem('app.reloaded-for'));
  afterEach(() => {
    meta.remove();
    sessionStorage.removeItem('app.reloaded-for');
  });

  function setup(loaded: string) {
    meta = document.createElement('meta');
    meta.name = 'app-version';
    meta.content = loaded;
    document.head.appendChild(meta);
    const events = new Subject<unknown>();
    const load = jasmine.createSpy('load');
    TestBed.configureTestingModule({
      providers: [
        { provide: DOCUMENT, useValue: document },
        { provide: Router, useValue: { events } },
        { provide: PAGE_LOADER, useValue: load },
      ],
    });
    const update = TestBed.inject(AppUpdate);
    const open = (url: string) => events.next(new NavigationEnd(1, url, url));
    const fail = (url: string, message: string) => events.next(new NavigationError(1, url, new TypeError(message)));
    return { update, load, open, fail };
  }

  it('lädt nach einem Update beim nächsten Seitenwechsel neu, nicht vorher und nur einmal', () => {
    const { update, load, open } = setup('v1');
    open('/kunden');
    update.seen('v2');
    expect(load).not.toHaveBeenCalled();
    open('/kunden?seite=2'); // dieselbe Seite: Eingaben könnten offen sein
    expect(load).not.toHaveBeenCalled();
    open('/belege');
    open('/reisen');
    expect(load).toHaveBeenCalledTimes(1);
  });

  it('tut bei gleichem Stand, ohne Angabe des Servers und in der Entwicklung nichts', () => {
    const { update, load, open } = setup('v1');
    open('/kunden');
    update.seen('v1');
    update.seen(null);
    open('/belege');
    expect(load).not.toHaveBeenCalled();
  });

  it('lokal (leerer Stand) lädt nie neu', () => {
    const { update, load, open, fail } = setup('');
    open('/kunden');
    update.seen('v2');
    open('/belege');
    fail('/reisen', 'Failed to fetch dynamically imported module: x');
    expect(load).not.toHaveBeenCalled();
  });

  it('öffnet die gewünschte Seite neu, wenn ihr Programmteil nicht mehr auf dem Server liegt', () => {
    const { load, open, fail } = setup('v1');
    open('/kunden');
    fail('/reisen', 'Irgendein anderer Fehler');
    expect(load).not.toHaveBeenCalled();
    fail('/reisen', 'Failed to fetch dynamically imported module: x');
    fail('/reisen', 'Failed to fetch dynamically imported module: x');
    expect(load).toHaveBeenCalledOnceWith('/reisen');
  });
});
