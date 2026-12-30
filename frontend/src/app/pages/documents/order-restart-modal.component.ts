import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { DocumentService, JourneyDocument } from '../../core/document.service';
import { httpErrorText } from '../../core/http-error';
import { JourneyTripOrderRow } from '../../core/journey.service';

/** Die Reise, soweit das Fenster sie braucht: gleich auf der Reise und im Beleg */
export interface RestartJourney {
  documents: Pick<JourneyDocument, 'id' | 'type' | 'number' | 'cancelled'>[];
  trip_order_list: JourneyTripOrderRow[];
}

/**
 * Fenster „Stornieren und neu“: Nach der Zusage ändert sich am Auftrag nichts mehr. Das Fenster zeigt, was storniert wird, und fragt den
 * Grund ab. Schließt mit der ID des neuen Entwurfs.
 */
@Component({
  selector: 'app-order-restart-modal',
  imports: [FormsModule],
  template: `
    <form (ngSubmit)="submit()" novalidate>
      <div class="modal-header">
        <h2 class="modal-title fs-5">{{ number }} stornieren und neu anlegen</h2>
        <button type="button" class="btn-close" aria-label="Schließen" (click)="modal.dismiss()"></button>
      </div>
      <div class="modal-body">
        <p>Der Auftrag wird storniert. Sie bekommen gleich einen neuen Entwurf mit denselben Angaben und können dort alles ändern.</p>
        @if (trips.length) {
          <p class="mb-1 fw-semibold">{{ trips.length === 1 ? 'Dieser Fahrtauftrag wird' : 'Diese ' + trips.length + ' Fahrtaufträge werden' }} mit storniert:</p>
          <ul class="small">
            @for (t of trips; track t.id) {
              <li>{{ t.number ?? 'Ohne Nummer' }}: {{ t.title }}, Bus {{ t.bus_no }} ({{ t.status_label }})@if (who(t); as w) {, {{ w }}}</li>
            }
          </ul>
          <p class="small">Busse und Fahrer sind danach frei. Mit dem neuen Auftrag teilen Sie sie neu ein.@if (issued) { Bitte informieren Sie die Fahrer, die ihren Auftrag schon haben. }</p>
        }
        @if (advance) { <p class="small">Die Anzahlung bleibt erhalten. Die spätere Rechnung zieht ab, was der Kunde bezahlt hat.</p> }
        <label class="form-label small mb-1" for="restartReason">Grund <span class="text-danger">*</span></label>
        <input type="text" class="form-control" id="restartReason" name="reason" maxlength="255" autocomplete="off" ngbAutofocus
               placeholder="z. B. Kunde braucht einen Bus mehr" [(ngModel)]="reason" [class.is-invalid]="!!reasonError()" />
        <div class="invalid-feedback">{{ reasonError() }}</div>
        @if (error()) { <div class="alert alert-danger py-2 small mt-3 mb-0" role="alert">{{ error() }}</div> }
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" (click)="modal.dismiss()">Abbrechen</button>
        <button type="submit" class="btn btn-danger" [disabled]="saving()">
          @if (saving()) { <span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> }
          Stornieren und neu
        </button>
      </div>
    </form>
  `,
})
export class OrderRestartModalComponent {
  modal = inject(NgbActiveModal);
  private api = inject(DocumentService);

  id = '';
  number = '';
  trips: JourneyTripOrderRow[] = [];
  issued = false;
  advance = false;

  reason = '';
  reasonError = signal<string | null>(null);
  error = signal<string | null>(null);
  saving = signal(false);

  /** Öffnet das Fenster zum festgeschriebenen Auftrag; liefert die ID des neuen Entwurfs, null bei Abbruch. */
  static ask(modals: NgbModal, orderId: string, j: RestartJourney): Promise<string | null> {
    const ref = modals.open(OrderRestartModalComponent, { centered: true, size: 'lg' });
    (ref.componentInstance as OrderRestartModalComponent).show(orderId, j);
    return ref.result.then((id: string) => id, () => null);
  }

  show(orderId: string, j: RestartJourney) {
    this.id = orderId;
    this.number = j.documents.find((d) => d.id === orderId)?.number ?? 'Auftrag';
    this.trips = j.trip_order_list.filter((t) => !t.cancelled_at);
    this.issued = this.trips.some((t) => t.status === 'ausgegeben');
    this.advance = j.documents.some((d) => d.type === 'anzahlung' && !d.cancelled);
  }

  who(t: JourneyTripOrderRow): string {
    return [t.vehicle, t.external_company, ...t.drivers].filter(Boolean).join(', ');
  }

  submit() {
    if (this.saving()) return;
    this.error.set(null);
    this.reasonError.set(this.reason.trim() ? null : 'Bitte einen Grund angeben.');
    if (this.reasonError()) {
      document.getElementById('restartReason')?.focus();
      return;
    }
    this.saving.set(true);
    this.api.restart(this.id, this.reason.trim()).subscribe({
      next: (d) => this.modal.close(d.id),
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.reasonError.set(e.error?.errors?.reason?.[0] ?? null);
        if (!this.reasonError()) this.error.set(httpErrorText(e, 'Der Auftrag konnte nicht storniert werden.'));
      },
    });
  }
}
