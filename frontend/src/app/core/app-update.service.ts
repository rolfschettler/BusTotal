import { DOCUMENT } from '@angular/common';
import { Injectable, InjectionToken, inject } from '@angular/core';
import { NavigationEnd, NavigationError, Router } from '@angular/router';

/** Diese Kopfzeile trägt jede Antwort der API: der Stand, der gerade auf dem Server läuft (Backend: AddAppVersion). */
export const VERSION_HEADER = 'X-App-Version';

const RELOADED_KEY = 'app.reloaded-for';

/** Seite neu laden; eigener Baustein, damit Tests nicht wirklich neu laden. */
export const PAGE_LOADER = new InjectionToken<(url?: string) => void>('PAGE_LOADER', {
  providedIn: 'root',
  factory: () => {
    const location = inject(DOCUMENT).location;
    return (url) => (url ? location.assign(url) : location.reload());
  },
});

const pathOf = (url: string) => url.split(/[?#]/)[0];

/**
 * Nach einem Update arbeitet ein offenes Fenster noch mit dem alten Programm im Speicher des Browsers. Dieser Dienst vergleicht den
 * Stand der geladenen Seite (`<meta name="app-version">`, vom Deploy-Skript gesetzt) mit dem des Servers und lädt beim nächsten
 * Seitenwechsel neu. Erst dann, weil die alte Seite verlassen ist und keine Eingabe mehr verloren gehen kann.
 * Lokal ist der Stand leer, dann geschieht nichts.
 */
@Injectable({ providedIn: 'root' })
export class AppUpdate {
  private load = inject(PAGE_LOADER);
  /** Stand des Programms in diesem Fenster; leer in der Entwicklung */
  readonly loaded = inject(DOCUMENT).querySelector<HTMLMetaElement>('meta[name="app-version"]')?.content ?? '';
  private server: string | null = null;
  private path: string | null = null;

  constructor() {
    inject(Router).events.subscribe((e) => {
      if (e instanceof NavigationEnd) {
        const path = pathOf(e.urlAfterRedirects);
        const left = this.path !== null && this.path !== path;
        this.path = path;
        if (left && this.outdated()) this.reload(this.server!);
      } else if (e instanceof NavigationError && this.loaded && isMissingFile(e.error)) {
        // Der Programmteil dieser Seite gehört zum alten Stand und liegt nicht mehr auf dem Server.
        this.reload(this.server ?? `ohne:${this.loaded}`, e.url);
      }
    });
  }

  /** Stand aus einer Antwort des Servers. */
  seen(version: string | null) {
    if (version) this.server = version;
  }

  private outdated() {
    return !!this.loaded && this.server !== null && this.server !== this.loaded;
  }

  /** Je Stand nur einmal, sonst lüde die Seite endlos neu, falls sie danach immer noch alt ist. */
  private reload(version: string, url?: string) {
    try {
      if (sessionStorage.getItem(RELOADED_KEY) === version) return;
      sessionStorage.setItem(RELOADED_KEY, version);
    } catch {
      return; // ohne Speicher keine Sicherung gegen endloses Neuladen
    }
    this.load(url);
  }
}

/** Meldungen von Chrome/Edge, Firefox und Safari, wenn ein Programmteil nicht geladen werden kann. */
function isMissingFile(error: unknown): boolean {
  return /dynamically imported module|importing a module script failed/i.test(String((error as Error)?.message ?? error));
}
