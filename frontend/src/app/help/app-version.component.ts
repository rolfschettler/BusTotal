import { HttpClient } from '@angular/common/http';
import { Component, computed, inject, signal } from '@angular/core';
import { isSuperadminHost } from '../core/app-info';
import { AppUpdate } from '../core/app-update.service';

interface VersionState {
  /** Version des Programms auf dem Server, zum Beispiel „60.11“ (Backend: SystemInfo::release) */
  program: string | null;
  development: boolean;
  /** Stand der Datenbank: Zahl der Migrationen, die das Programm kennt und die ausgeführt sind */
  database: number;
  /** Migrationen, die der Datenbank fehlen */
  missing: number;
  /** Migrationen in der Datenbank, die das Programm nicht kennt: Sie ist neuer als das Programm */
  unknown: number;
}

/** Version aus der Kennung des Deploy-Skripts: „20270102-131838-60.11-00c2c49“ wird „60.11“. */
export const releaseOf = (version: string): string | null => /^\d{8}-\d{6}-(\d+\.\d+)-/.exec(version)?.[1] ?? null;

/**
 * Auf der Hilfeseite: Version des Programms, Stand der Datenbank und ob beide zusammenpassen.
 * Die Zahl vor dem Punkt ist der Datenbankstand, den das Programm braucht, die dahinter zählt die Programmänderungen seitdem.
 */
@Component({
  selector: 'app-version',
  template: `
    @if (program(); as p) {
      <section class="small mt-4 px-3" aria-label="Version">
        <div class="fw-semibold mb-1">Version</div>
        <div>Programm: <strong>{{ p }}</strong>@if (state()?.development) { (in Entwicklung) }</div>
        @if (state(); as s) {
          <div>Datenbank: <strong>{{ s.database }}</strong></div>
          @if (problem(); as text) {
            <div class="text-danger mt-1"><i class="bi bi-exclamation-triangle me-1" aria-hidden="true"></i>{{ text }}</div>
          } @else {
            <div class="text-success mt-1"><i class="bi bi-check-circle me-1" aria-hidden="true"></i>Programm und Datenbank passen zusammen.</div>
          }
        }
      </section>
    }
  `,
})
export class AppVersionComponent {
  /** Das Programm in diesem Fenster; es kann älter sein als das auf dem Server */
  private loaded = releaseOf(inject(AppUpdate).loaded);
  state = signal<VersionState | null>(null);
  program = computed(() => this.loaded ?? this.state()?.program ?? null);

  problem = computed(() => {
    const s = this.state();
    if (!s) return null;
    if (s.missing) return `Passt nicht: Der Datenbank ${s.missing === 1 ? 'fehlt 1 Änderung' : `fehlen ${s.missing} Änderungen`}. Bitte dem Administrator melden.`;
    if (s.unknown) return 'Passt nicht: Die Datenbank ist neuer als das Programm. Bitte dem Administrator melden.';
    if (this.loaded && s.program && this.loaded !== s.program) return `Auf dem Server läuft schon ${s.program}. Bitte die Seite neu laden (F5).`;
    return null;
  });

  constructor() {
    // Der Betreiber ist bei keiner Firma angemeldet, dort gibt es keine Firmendatenbank
    if (isSuperadminHost()) return;
    // Die Hilfe funktioniert auch ohne diese Angabe
    inject(HttpClient).get<VersionState>('/api/version').subscribe({ next: (s) => this.state.set(s), error: () => {} });
  }
}
