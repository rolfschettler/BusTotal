import { Component, inject, signal } from '@angular/core';
import { InvoiceFolderService } from '../../core/invoice-folder.service';
import { HelpLinkComponent } from '../../help/help-link.component';

/** Reiter „Dieser PC“: was nur für diesen Arbeitsplatz gilt. Jeder Benutzer darf es ändern, es betrifft keine Firmendaten. */
@Component({
  selector: 'app-this-pc',
  imports: [HelpLinkComponent],
  template: `
    <div class="form-page">
      <div class="form-area">
        <div class="section-title">Ordner für E-Rechnungen <app-help-link topic="einstellungen" anchor="dieser-pc" label="Ordner für E-Rechnungen" /></div>
        @if (folder.supported) {
          <p class="mb-3" role="status">
            @if (folder.name(); as name) { E-Rechnungen landen auf diesem PC im Ordner <strong>{{ name }}</strong>. }
            @else { E-Rechnungen landen auf diesem PC im <strong>Download-Ordner</strong> des Browsers. }
          </p>
          <div class="d-flex flex-wrap gap-2">
            <button type="button" class="btn btn-outline-secondary" (click)="choose()">
              <i class="bi bi-folder2-open me-1" aria-hidden="true"></i>{{ folder.name() ? 'Anderen Ordner wählen …' : 'Ordner wählen …' }}
            </button>
            @if (folder.name()) { <button type="button" class="btn btn-outline-secondary" (click)="forget()">Wieder Download-Ordner verwenden</button> }
          </div>
          @if (error()) { <div class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error() }}</div> }
          <div class="form-text mt-3">
            Gilt nur für diesen PC und diesen Browser. Manchmal fragt der Browser, ob er in den Ordner schreiben darf: Bitte erlauben.
          </div>
        } @else {
          <p class="mb-0">E-Rechnungen landen im <strong>Download-Ordner</strong> des Browsers. Einen eigenen Ordner können Sie nur in Chrome oder Edge am PC wählen.</p>
        }
      </div>
    </div>
  `,
})
export class ThisPcComponent {
  folder = inject(InvoiceFolderService);
  error = signal<string | null>(null);

  choose() {
    return this.run(() => this.folder.choose());
  }

  forget() {
    return this.run(() => this.folder.forget());
  }

  private async run(action: () => Promise<unknown>) {
    this.error.set(null);
    try {
      await action();
    } catch {
      this.error.set('Der Ordner konnte nicht übernommen werden. Bitte wählen Sie einen anderen, zum Beispiel einen neuen Ordner unter „Dokumente“.');
    }
  }
}
