import { HttpClient } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { isSuperadminHost } from '../core/app-info';
import { AppUpdate } from '../core/app-update.service';

interface DatabaseState {
  /** Tag der letzten Änderung am Aufbau der Datenbank (JJJJ-MM-TT) */
  date: string | null;
  current: boolean;
}

const day = (y: string, m: string, d: string) => `${d}.${m}.${y}`;

/** „20270102-131838-a360d91“ (Deploy-Skript) als „02.01.2027, 13:18 Uhr (a360d91)“; ohne Angabe läuft die Entwicklung. */
export function versionText(version: string): string {
  const m = /^(\d{4})(\d\d)(\d\d)-(\d\d)(\d\d)\d\d-(.+)$/.exec(version);
  return m ? `${day(m[1], m[2], m[3])}, ${m[4]}:${m[5]} Uhr (${m[6]})` : version || 'Entwicklung';
}

/** Unten auf der Hilfeseite: welches Programm in diesem Fenster läuft und auf welchem Stand die Datenbank der Firma ist. */
@Component({
  selector: 'app-version',
  template: `
    <p class="small text-body-secondary mt-3 mb-0">
      Programm: {{ program }}@if (database(); as d) { · Datenbank: {{ d }} }
    </p>
  `,
})
export class AppVersionComponent {
  program = versionText(inject(AppUpdate).loaded);
  database = signal('');

  constructor() {
    // Der Betreiber ist bei keiner Firma angemeldet, dort gibt es keine Firmendatenbank
    if (isSuperadminHost()) return;
    inject(HttpClient).get<DatabaseState>('/api/database-state').subscribe({
      next: (s) => {
        const [y, m, d] = (s.date ?? '').split('-');
        this.database.set([d ? day(y, m, d) : '', s.current ? '(aktuell)' : '(nicht aktuell, bitte dem Administrator melden)'].join(' ').trim());
      },
      error: () => {}, // Die Hilfe funktioniert auch ohne diese Angabe
    });
  }
}
