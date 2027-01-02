import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { MailService } from '../../core/mail.service';
import { FormErrorsDirective } from '../../shared/form-errors.directive';

/** Fragt bei jeder Testmail, wohin sie gehen soll. Klappt es nicht, bleibt das Fenster offen und nennt den Grund. */
@Component({
  selector: 'app-test-mail-modal',
  imports: [FormsModule, FormErrorsDirective],
  template: `
    <form (ngSubmit)="send()" [(appFormErrors)]="errors" novalidate>
      <div class="modal-header">
        <h2 class="modal-title fs-5">Testmail senden</h2>
        <button type="button" class="btn-close" aria-label="Schließen" [disabled]="sending()" (click)="modal.dismiss()"></button>
      </div>
      <div class="modal-body">
        <label class="form-label" for="test_to">An <span class="text-danger">*</span></label>
        <input type="email" class="form-control" id="test_to" name="to" autocomplete="off" spellcheck="false" maxlength="255" ngbAutofocus [(ngModel)]="to" [disabled]="sending()" />
        <div class="form-text">Eine Adresse, deren Mails Sie lesen können.@if (copyTo) { Eine Kopie geht an {{ copyTo }}. }</div>
        @if (error()) { <div class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error() }}</div> }
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" [disabled]="sending()" (click)="modal.dismiss()">Abbrechen</button>
        <button type="submit" class="btn btn-primary" [disabled]="sending()">
          @if (sending()) { <span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Wird gesendet … }
          @else { <i class="bi bi-send me-1" aria-hidden="true"></i>Senden }
        </button>
      </div>
    </form>
  `,
})
export class TestMailModalComponent {
  modal = inject(NgbActiveModal);
  private api = inject(MailService);

  to = '';
  copyTo: string | null = null;
  sending = signal(false);
  error = signal<string | null>(null);
  errors = signal<Record<string, string>>({});

  /** Öffnet das Fenster; liefert die Erfolgsmeldung, null beim Abbrechen. `to`: Vorschlag aus der .env des Servers */
  static ask(modals: NgbModal, to: string | null, copyTo: string | null): Promise<string | null> {
    const ref = modals.open(TestMailModalComponent, { centered: true, backdrop: 'static', beforeDismiss: () => !(ref.componentInstance as TestMailModalComponent).sending() });
    Object.assign(ref.componentInstance, { to: to ?? '', copyTo });
    return ref.result.then((text: string) => text, () => null);
  }

  send() {
    if (this.sending()) return;
    const to = this.to.trim();
    this.error.set(null);
    this.errors.set(!to ? { to: 'Bitte die E-Mail-Adresse eintragen.' } : /^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(to) ? {} : { to: 'Bitte eine gültige E-Mail-Adresse angeben.' });
    if (Object.keys(this.errors()).length) return;
    this.sending.set(true);
    this.api.test(to).subscribe({
      next: (r) => {
        this.sending.set(false);
        if (r.ok) this.modal.close(r.message);
        else this.error.set(r.message);
      },
      error: (e: HttpErrorResponse) => {
        this.sending.set(false);
        this.errors.set(fieldErrors(e));
        if (!Object.keys(this.errors()).length) this.error.set(httpErrorText(e, 'Die Testmail konnte nicht gesendet werden.'));
      },
    });
  }
}
