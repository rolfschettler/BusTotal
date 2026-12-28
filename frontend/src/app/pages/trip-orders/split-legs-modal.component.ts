import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { httpErrorText } from '../../core/http-error';
import { TripOrder, TripOrderService } from '../../core/trip-order.service';

/** Fenster „Strecken abtrennen“: anderer Bus oder Fahrer für einen Teil der Reise, oder der Bus fährt zwischendurch nach Hause. */
@Component({
  selector: 'app-split-legs-modal',
  imports: [FormsModule],
  template: `
    <form (ngSubmit)="submit()" novalidate>
      <div class="modal-header">
        <h2 class="modal-title fs-5">Strecken abtrennen</h2>
        <button type="button" class="btn-close" aria-label="Schließen" (click)="modal.dismiss()"></button>
      </div>
      <div class="modal-body">
        <p>Die gewählten Strecken werden ein eigener Fahrtauftrag. Dafür teilen Sie Bus und Fahrer neu ein.</p>
        <fieldset class="mb-3">
          <legend class="form-label fs-6">Welche Strecken? <span class="text-danger">*</span></legend>
          @for (l of order.legs; track l.id; let i = $index) {
            <div class="form-check">
              <input class="form-check-input" type="checkbox" [id]="'split_' + i" [name]="'split_' + i" [(ngModel)]="picked[l.id]" (ngModelChange)="legsError.set(null)" [class.is-invalid]="!!legsError()" />
              <label class="form-check-label" [for]="'split_' + i">{{ l.title }}</label>
            </div>
          }
          @if (legsError(); as le) { <div class="invalid-feedback d-block" role="alert">{{ le }}</div> }
        </fieldset>
        <fieldset>
          <legend class="form-label fs-6">Wo ist der Bus zwischen den getrennten Strecken?</legend>
          <div class="form-check">
            <input class="form-check-input" type="radio" name="home" id="split_stay" [value]="false" [(ngModel)]="home" />
            <label class="form-check-label" for="split_stay">Er bleibt am Ziel</label>
          </div>
          <div class="form-check">
            <input class="form-check-input" type="radio" name="home" id="split_home" [value]="true" [(ngModel)]="home" />
            <label class="form-check-label" for="split_home">Er fährt zum Betriebshof</label>
          </div>
          @if (home) { <div class="form-text">Die zusätzlichen Leerkilometer sind im bestätigten Preis nicht enthalten.</div> }
        </fieldset>
        @if (error()) { <div class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error() }}</div> }
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" (click)="modal.dismiss()">Abbrechen</button>
        <button type="submit" class="btn btn-primary" [disabled]="saving()">Abtrennen</button>
      </div>
    </form>
  `,
})
export class SplitLegsModalComponent {
  modal = inject(NgbActiveModal);
  private api = inject(TripOrderService);

  /** Setzt der Aufrufer vor dem ersten Anzeigen. */
  order!: TripOrder;
  picked: Record<string, boolean> = {};
  home = false;
  /** Zu wenige oder alle Strecken gewählt: steht rot bei der Auswahl */
  legsError = signal<string | null>(null);
  error = signal<string | null>(null);
  saving = signal(false);

  submit() {
    if (this.saving()) return;
    const legs = this.order.legs.filter((l) => this.picked[l.id]).map((l) => l.id);
    if (!legs.length || legs.length === this.order.legs.length) {
      this.legsError.set(legs.length ? 'Mindestens eine Strecke muss in diesem Fahrtauftrag bleiben.' : 'Bitte wählen Sie mindestens eine Strecke.');
      return;
    }
    this.error.set(null);
    this.saving.set(true);
    this.api.split(this.order.id, legs, this.home).subscribe({
      next: (o) => this.modal.close(o),
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.error.set(httpErrorText(e, 'Die Strecken konnten nicht abgetrennt werden.'));
      },
    });
  }
}

/** Liefert den neuen Fahrtauftrag, oder null nach „Abbrechen“. */
export function askSplit(modals: NgbModal, order: TripOrder): Promise<TripOrder | null> {
  const ref = modals.open(SplitLegsModalComponent, { centered: true });
  ref.componentInstance.order = order;
  return ref.result.then((o) => o, () => null);
}
