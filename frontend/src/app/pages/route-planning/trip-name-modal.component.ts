import { Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';

export interface TripNameOptions {
  title: string;
  /** Vorgeschlagener Name, steht fertig im Feld */
  name: string;
  /** Neuer Vorschlag „Von – Nach“, wenn die Strecke inzwischen anders heißt als die Vorlage */
  suggestion?: string | null;
  /** Hinweise zum Speichern, zum Beispiel was nicht mitgespeichert wird */
  notes?: string[];
  confirmLabel: string;
}

/**
 * Fenster beim Speichern einer Vorlage: Der Name wird genau dann erfragt, wenn er gebraucht wird, statt als Feld auf der Seite
 * übersehen zu werden. Enter speichert. Öffnen über askTripName().
 */
@Component({
  selector: 'app-trip-name-modal',
  imports: [FormsModule],
  template: `
    <form (ngSubmit)="submit()" novalidate>
      <div class="modal-header">
        <h2 class="modal-title fs-5">{{ options.title }}</h2>
        <button type="button" class="btn-close" aria-label="Schließen" (click)="modal.dismiss()"></button>
      </div>
      <div class="modal-body">
        <label class="form-label" for="tripName">Name der Vorlage <span class="text-danger">*</span></label>
        <input type="text" class="form-control form-control-lg" id="tripName" name="tripName" maxlength="150" autocomplete="off" ngbAutofocus
               (focus)="$any($event.target).select()" [(ngModel)]="name" [class.is-invalid]="!!error()" />
        @if (error(); as e) { <div class="invalid-feedback d-block" role="alert">{{ e }}</div> }
        @if (options.suggestion; as s) {
          <div class="form-text">
            Die Strecke heißt jetzt anders. Vorschlag: „{{ s }}“
            <button type="button" class="btn btn-link btn-sm p-0 align-baseline" (click)="name = s">Als Namen übernehmen</button>
          </div>
        }
        @for (n of options.notes; track n) { <div class="form-text">{{ n }}</div> }
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" (click)="modal.dismiss()">Abbrechen</button>
        <button type="submit" class="btn btn-primary">{{ options.confirmLabel }}</button>
      </div>
    </form>
  `,
})
export class TripNameModalComponent {
  modal = inject(NgbActiveModal);

  /** Setzt askTripName() vor dem ersten Anzeigen. */
  set options(value: TripNameOptions) {
    this.settings = value;
    this.name = value.name;
  }
  get options(): TripNameOptions {
    return this.settings;
  }
  private settings!: TripNameOptions;

  name = '';
  error = signal<string | null>(null);

  submit() {
    const name = this.name.trim();
    if (!name) {
      this.error.set('Bitte einen Namen angeben.');
      return;
    }
    this.modal.close(name);
  }
}

/** Öffnet das Fenster; liefert den Namen oder null bei Abbruch. */
export function askTripName(modals: NgbModal, options: TripNameOptions): Promise<string | null> {
  const ref = modals.open(TripNameModalComponent, { centered: true });
  (ref.componentInstance as TripNameModalComponent).options = options;
  return ref.result.then(
    (name: string) => name,
    () => null,
  );
}
