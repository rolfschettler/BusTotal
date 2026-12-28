import { Component, inject } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { HelpLinkComponent } from '../../help/help-link.component';

export interface QuoteOptions {
  /** Bundesland für Feiertage; leer: Betriebssitz */
  holidayState: string;
  surcharge: number | null;
}

export interface QuoteDialogData extends QuoteOptions {
  states: { value: string; label: string }[];
  companyState: string | null;
  defaultsError: string | null;
  /** Fahrt mit ermäßigtem Steuersatz, die dafür zu lang ist */
  reducedTooLong: boolean;
}

/**
 * Fenster bei „Angebot erstellen“: die Angaben, die nur das Angebot braucht, stehen dort, wo man die Taste klickt, statt als Block
 * auf der Seite. Vorbelegt, Enter erstellt das Angebot. Öffnen über askQuoteOptions().
 */
@Component({
  selector: 'app-quote-options-modal',
  imports: [FormsModule, HelpLinkComponent],
  template: `
    <form (ngSubmit)="submit()" novalidate>
      <div class="modal-header">
        <h2 class="modal-title fs-5">Angebot erstellen <app-help-link topic="strecken" anchor="angebot-aus-tour" label="Angebot aus der Tour" /></h2>
        <button type="button" class="btn-close" aria-label="Schließen" (click)="modal.dismiss()"></button>
      </div>
      <div class="modal-body">
        <div class="row g-2">
          <div class="col-8">
            <label class="form-label" for="holidayState">Feiertage in</label>
            <select id="holidayState" name="holidayState" class="form-select" [(ngModel)]="holidayState">
              <option value="">{{ companyStateLabel() ? 'Betriebssitz (' + companyStateLabel() + ')' : 'Kein Bundesland' }}</option>
              @for (s of data.states; track s.value) { <option [value]="s.value">{{ s.label }}</option> }
            </select>
          </div>
          <div class="col-4">
            <label class="form-label" for="surcharge">Zuschlag (%)</label>
            <input id="surcharge" name="surcharge" type="number" min="0" max="100" step="1" class="form-control" ngbAutofocus [(ngModel)]="surcharge" [class.is-invalid]="invalid" />
            <div class="invalid-feedback">Bitte 0 bis 100 Prozent.</div>
          </div>
        </div>
        @if (data.defaultsError; as de) {
          <div class="form-text text-danger">{{ de }}</div>
        } @else if (!holidayState && !data.companyState) {
          <div class="form-text text-warning-emphasis">Ohne Bundesland werden Feiertage nicht erkannt.</div>
        }
        @if (data.reducedTooLong) {
          <div class="alert alert-warning py-2 small mt-3 mb-0" role="status">
            Diese Fahrt ist länger als 50 km. Der ermäßigte Steuersatz gilt nur innerhalb einer Gemeinde oder bis 50 km Beförderungsstrecke
            (bei Fahrten ins Ausland zählt nur der Inlandsteil). Bitte die Fahrtart und den Steuersatz im Angebot prüfen.
          </div>
        }
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" (click)="modal.dismiss()">Abbrechen</button>
        <button type="submit" class="btn btn-primary">Angebot erstellen</button>
      </div>
    </form>
  `,
})
export class QuoteOptionsModalComponent {
  modal = inject(NgbActiveModal);

  /** Setzt askQuoteOptions() vor dem ersten Anzeigen. */
  set options(value: QuoteDialogData) {
    this.data = value;
    this.holidayState = value.holidayState;
    this.surcharge = value.surcharge;
  }
  data!: QuoteDialogData;

  holidayState = '';
  surcharge: number | null = null;

  companyStateLabel(): string | null {
    return this.data.states.find((s) => s.value === this.data.companyState)?.label ?? null;
  }

  /** Nach dem ersten Versuch: rot, solange der Zuschlag nicht passt */
  submitted = false;
  get invalid(): boolean {
    return this.submitted && ((this.surcharge ?? 0) < 0 || (this.surcharge ?? 0) > 100);
  }

  submit() {
    this.submitted = true;
    if (this.invalid) return;
    this.modal.close({ holidayState: this.holidayState, surcharge: this.surcharge } satisfies QuoteOptions);
  }
}

/** Öffnet das Fenster; liefert die Angaben oder null bei Abbruch. */
export function askQuoteOptions(modals: NgbModal, data: QuoteDialogData): Promise<QuoteOptions | null> {
  const ref = modals.open(QuoteOptionsModalComponent, { centered: true });
  (ref.componentInstance as QuoteOptionsModalComponent).options = data;
  return ref.result.then(
    (result: QuoteOptions) => result,
    () => null,
  );
}
