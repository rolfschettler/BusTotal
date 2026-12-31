import { Component, effect, inject, signal } from '@angular/core';
import { BusyService } from '../core/busy.service';

/** „Bitte warten“ über der ganzen Seite, solange ein längerer Schritt läuft. Wird einmal in der Wurzel der App eingebunden. */
@Component({
  selector: 'app-busy',
  template: `
    <div role="status">
      @if (busy.current(); as b) {
        <div class="busy-screen">
          <div class="busy-box">
            <span class="spinner-border text-primary" aria-hidden="true"></span>
            <div>
              <div class="fs-5 fw-semibold">{{ b.title }}</div>
              @if (b.detail) { <div>{{ b.detail }}</div> }
              @if (long()) { <div class="mt-1">Das dauert diesmal etwas länger. Bitte warten Sie, es läuft noch.</div> }
            </div>
          </div>
        </div>
      }
    </div>
  `,
})
export class BusyComponent {
  readonly busy = inject(BusyService);
  readonly long = signal(false);

  constructor() {
    effect((done) => {
      this.long.set(false);
      if (!this.busy.current()) return;
      const timer = setTimeout(() => this.long.set(true), 4000);
      done(() => clearTimeout(timer));
    });
  }
}
