import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { fieldErrors, httpErrorText, isUnreachable } from '../core/http-error';
import { MailDraft, MailRecipient, MailService, MailSubject, SentMail } from '../core/mail.service';
import { PrintPreviewService } from '../core/print-preview.service';
import { FormErrorsDirective } from './form-errors.directive';

const addresses = (text: string) => text.split(/[,;\s]+/).filter(Boolean);

/** Was nach dem Senden oben auf der Seite steht */
export interface MailResult {
  mails: SentMail[];
  text: string;
}

/**
 * Versandfenster für Beleg und Fahrtauftrag: Empfänger, Betreff und Text sind ausgefüllt und für diese eine Mail änderbar.
 * Klappt das Senden nicht, bleibt es mit allen Eingaben offen und nennt Grund und Lösung.
 */
@Component({
  selector: 'app-mail-modal',
  imports: [FormsModule, FormErrorsDirective, DatePipe],
  template: `
    <form (ngSubmit)="send()" [(appFormErrors)]="errors" novalidate>
      <div class="modal-header">
        <h2 class="modal-title fs-5">{{ title }} per E-Mail senden</h2>
        <button type="button" class="btn-close" aria-label="Schließen" [disabled]="sending()" (click)="modal.dismiss()"></button>
      </div>
      <div class="modal-body">
        @if (loadError(); as e) {
          <div class="alert alert-danger py-2 mb-0" role="alert">{{ e }}</div>
        } @else if (!draft()) {
          <div class="d-flex justify-content-center py-4"><div class="spinner-border text-primary"></div></div>
        }
        @if (draft(); as d) {
          @switch (d.status) {
            @case ('setup') {
              <p class="mb-0">Das Postfach Ihrer Firma ist noch nicht eingerichtet, deshalb kann das Programm nichts verschicken.
                {{ d.can_setup ? 'Tragen Sie es einmal ein, danach geht es hier mit zwei Klicks.' : 'Bitte wenden Sie sich an Ihren Administrator: Er trägt es unter Einstellungen, Reiter „E-Mail“ ein.' }}</p>
            }
            @case ('off') { <p class="mb-0">Der E-Mail-Versand ist auf diesem Server noch nicht eingeschaltet. Bitte wenden Sie sich an den Betreiber.</p> }
            @default {
              @if (d.mode === 'log') { <div class="alert alert-info py-2">Probebetrieb: Das Programm tut nur so, als ob es sendet. Der Empfänger bekommt nichts.</div> }
              @if (d.mode === 'test') { <div class="alert alert-info py-2">Probebetrieb: Die Mail geht an die Testadresse {{ d.test_to }}, nicht an den Empfänger.</div> }
              @if (d.last; as l) { <div class="alert alert-warning py-2">Schon verschickt am {{ l.at | date: 'dd.MM.yyyy, HH:mm' }} Uhr an {{ l.to.join(', ') }}.</div> }
              @if (d.note) { <p>{{ d.note }}</p> }
              <div class="mb-3">
                <label class="form-label" for="mail_to">An <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="mail_to" name="to" autocomplete="off" spellcheck="false" maxlength="1000" [attr.ngbAutofocus]="d.to ? null : ''" [(ngModel)]="to" [disabled]="sending()" />
                <div class="form-text">Mehrere Adressen mit Komma trennen.@if (d.copy_to && d.mode === 'live') { Eine Kopie geht an {{ d.copy_to }}, der Empfänger sieht das nicht. }</div>
                @if (others().length) {
                  <div class="d-flex flex-wrap align-items-center gap-2 mt-2">
                    <span class="small">Stattdessen an:</span>
                    @for (r of others(); track r.email) {
                      <button type="button" class="btn btn-sm btn-outline-secondary" [title]="r.email" [disabled]="sending()" (click)="choose(r)">{{ r.label }}</button>
                    }
                  </div>
                }
                @if (d.save_to) {
                  <div class="form-check mt-2">
                    <input class="form-check-input" type="checkbox" id="mail_save" name="save_address" [(ngModel)]="saveAddress" [disabled]="sending()" />
                    <label class="form-check-label" for="mail_save">{{ d.save_to }}</label>
                  </div>
                }
              </div>
              <!-- Vor dem Text: Was verschickt wird, muss ohne Blättern zu sehen sein -->
              <div class="mb-3">
                <div class="form-label">Verschickt wird@if (d.format; as f) {: <strong>{{ f.label }}</strong> }</div>
                @if (d.format?.note; as n) { <p class="small text-body-secondary mb-1">{{ n }}</p> }
                @for (a of d.attachments; track a.name) {
                  <div class="d-flex align-items-center gap-3 mb-1">
                    <span><i class="bi bi-paperclip me-1" aria-hidden="true"></i>{{ a.name }}</span>
                    @if (a.kind !== 'xml') { <button type="button" class="btn btn-sm btn-outline-secondary" (click)="view(a.name)">Ansehen</button> }
                  </div>
                }
              </div>
              <div class="mb-3">
                <label class="form-label" for="mail_subject">Betreff <span class="text-danger">*</span></label>
                <input type="text" class="form-control" id="mail_subject" name="subject" autocomplete="off" maxlength="200" [(ngModel)]="subject" [disabled]="sending()" />
              </div>
              <div class="mb-3">
                <label class="form-label" for="mail_body">Text <span class="text-danger">*</span></label>
                <textarea class="form-control" id="mail_body" name="body" rows="13" maxlength="20000" [(ngModel)]="body" [disabled]="sending()"></textarea>
              </div>
            }
          }
          @if (error()) { <div class="alert alert-danger py-2 mt-3 mb-0" role="alert">{{ error() }}</div> }
        }
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" [disabled]="sending()" (click)="modal.dismiss()">{{ draft()?.status === 'ready' ? 'Abbrechen' : 'Schließen' }}</button>
        @if (draft()?.status === 'ready') {
          <button type="submit" class="btn btn-primary" [disabled]="sending()">
            @if (sending()) { <span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span>Wird gesendet … }
            @else { <i class="bi bi-send me-1" aria-hidden="true"></i>{{ unclear() ? 'Trotzdem noch einmal senden' : 'Senden' }} }
          </button>
        } @else if (draft()?.status === 'setup' && draft()?.can_setup) {
          <button type="button" class="btn btn-primary" (click)="setup()">E-Mail einrichten</button>
        }
      </div>
    </form>
  `,
})
export class MailModalComponent {
  modal = inject(NgbActiveModal);
  private api = inject(MailService);
  private preview = inject(PrintPreviewService);
  private router = inject(Router);

  title = '';
  private subjectOf!: MailSubject;
  draft = signal<MailDraft | null>(null);
  loadError = signal<string | null>(null);
  error = signal<string | null>(null);
  errors = signal<Record<string, string>>({});
  sending = signal(false);
  /** Der letzte Versuch brach mittendrin ab: Die Mail könnte schon draußen sein */
  unclear = signal(false);

  to = '';
  subject = '';
  body = '';
  saveAddress = true;
  /** Die Anrede, die gerade im Text steht, damit ein anderer Empfänger seine eigene bekommt */
  private greeting = '';
  private requestId = crypto.randomUUID();

  /** Öffnet das Fenster; null, wenn nichts gesendet wurde. `title`: „Rechnung RE-1“ */
  static ask(modals: NgbModal, subject: MailSubject, title: string): Promise<MailResult | null> {
    const ref = modals.open(MailModalComponent, {
      centered: true, size: 'lg', scrollable: false, backdrop: 'static',
      beforeDismiss: () => !(ref.componentInstance as MailModalComponent).sending(),
    });
    (ref.componentInstance as MailModalComponent).show(subject, title);
    return ref.result.then((r: MailResult) => r, () => null);
  }

  show(subject: MailSubject, title: string) {
    this.subjectOf = subject;
    this.title = title;
    this.api.draft(subject).subscribe({
      next: (d) => {
        this.to = d.to;
        this.subject = d.subject;
        this.body = d.body;
        this.greeting = d.greeting;
        this.draft.set(d);
      },
      error: (e: HttpErrorResponse) => this.loadError.set(httpErrorText(e, 'Das Fenster konnte nicht geladen werden.')),
    });
  }

  /** Bekannte Adressen, die noch nicht im Feld stehen */
  others(): MailRecipient[] {
    const now = addresses(this.to.toLowerCase());
    return (this.draft()?.recipients ?? []).filter((r) => !now.includes(r.email.toLowerCase()));
  }

  choose(r: MailRecipient) {
    this.to = r.email;
    // Nur die Anrede, die das Programm geschrieben hat; eine eigene bleibt stehen
    if (this.greeting && this.body.startsWith(this.greeting)) this.body = r.greeting + this.body.slice(this.greeting.length);
    this.greeting = r.greeting;
  }

  view(name: string) {
    this.preview.open({ title: name, filename: name, load: () => this.api.attachment(this.subjectOf), viewOnly: true });
  }

  setup() {
    this.modal.dismiss();
    void this.router.navigate(['/einstellungen'], { queryParams: { reiter: 'email' } });
  }

  send() {
    const d = this.draft();
    if (this.sending() || d?.status !== 'ready') return;
    this.error.set(null);
    const list = addresses(this.to);
    const wrong = list.find((a) => !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(a));
    const errors = {
      ...(list.length ? (wrong ? { to: `„${wrong}“ ist keine gültige E-Mail-Adresse.` } : {}) : { to: 'Bitte die E-Mail-Adresse des Empfängers eintragen.' }),
      ...(this.subject.trim() ? {} : { subject: 'Bitte einen Betreff eingeben.' }),
      ...(this.body.trim() ? {} : { body: 'Bitte einen Text eingeben.' }),
    } as Record<string, string>;
    this.errors.set(errors);
    if (Object.keys(errors).length) return;

    this.sending.set(true);
    this.api.send(this.subjectOf, { request_id: this.requestId, to: this.to, subject: this.subject.trim(), body: this.body, save_address: !!d.save_to && this.saveAddress }).subscribe({
      next: (r) => {
        this.sending.set(false);
        this.modal.close({
          mails: r.mails,
          text: d.mode === 'log' ? 'Probebetrieb: Die E-Mail ist als verschickt eingetragen, der Empfänger hat nichts bekommen.'
            : d.mode === 'test' ? `Probebetrieb: E-Mail verschickt an die Testadresse ${d.test_to}.` : `E-Mail verschickt an ${list.join(', ')}.`,
        } satisfies MailResult);
      },
      error: (e: HttpErrorResponse) => {
        this.sending.set(false);
        // Ohne Antwort weiß niemand, ob die Mail hinausging: Mit derselben Kennung sendet der Server nicht doppelt
        if (!isUnreachable(e)) this.requestId = crypto.randomUUID();
        this.unclear.set(!!e.error?.unclear);
        const fields = fieldErrors(e);
        this.errors.set(Object.fromEntries(Object.entries(fields).filter(([k]) => ['to', 'subject', 'body'].includes(k))));
        if (!Object.keys(this.errors()).length) this.error.set(httpErrorText(e, 'Die E-Mail konnte nicht gesendet werden.'));
      },
    });
  }
}
