import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, inject, input, output, signal } from '@angular/core';
import { FormBuilder, ReactiveFormsModule, Validators } from '@angular/forms';
import { ContactNote, ContactsResponse, DocumentService } from '../../core/document.service';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { FormErrorsDirective } from '../../shared/form-errors.directive';

/**
 * Kontakte zu einem festgeschriebenen Angebot: Hat der Kunde reagiert, wann wird nachgefasst. Das Angebot bleibt unverändert (GoBD),
 * die Einträge stehen daneben und werden nie geändert; eine Korrektur ist ein neuer Eintrag.
 * Gestaltung nach docs/ClaudeCodePatterns/EditFormPattern.md (Inline-Formular, genau eine gefüllte Taste).
 */
@Component({
  selector: 'app-document-contacts',
  imports: [FormErrorsDirective, DatePipe, ReactiveFormsModule],
  template: `
    <div class="form-area mb-3">
      <div class="section-title fs-4">Kunde und Nachfassen</div>

      @if (message(); as m) {
        <div class="alert py-2" [class.alert-success]="m.ok" [class.alert-danger]="!m.ok" role="status">{{ m.text }}</div>
      }

      @if (data(); as r) {
        @let l = latest();
        @if (closed()) {
          <p>{{ closed() }}</p>
        } @else if (l) {
          <p class="fs-5 mb-3">
            @switch (l.result) {
              @case ('zugesagt') { <span class="badge text-bg-success">Kunde hat zugesagt</span> Als Nächstes die Auftragsbestätigung erstellen. }
              @case ('abgesagt') { <span class="badge text-bg-secondary">Kunde hat abgesagt</span> Der Vorgang ist erledigt. Meldet sich der Kunde doch noch, tragen Sie es hier ein. }
              @default {
                <span class="badge text-bg-warning">Noch keine Antwort</span>
                @if (l.follow_up_on) { Nachfassen am {{ l.follow_up_on | date: 'dd.MM.yyyy' }}. }
              }
            }
          </p>
        } @else {
          <p class="fs-5 mb-3"><span class="badge text-bg-warning">Noch keine Antwort</span> Ohne Kontakt steht das Angebot {{ r.follow_up_days }} Tage nach dem Festschreiben unter „Nachfassen“, bei naher Abfahrt sofort.</p>
        }

        @if (r.notes.length) {
          <div class="table-responsive mb-3">
            <table class="table table-sm align-middle bg-white mb-0">
              <thead><tr><th>Datum</th><th>Wie</th><th>Ergebnis</th><th>Notiz</th><th>Nachfassen am</th><th>Von</th></tr></thead>
              <tbody>
                @for (n of r.notes; track n.id) {
                  <tr>
                    <td>{{ n.contacted_on | date: 'dd.MM.yyyy' }}</td>
                    <td>{{ label(r.channels, n.channel) }}</td>
                    <td>{{ label(r.results, n.result) }}</td>
                    <td>{{ n.note }}</td>
                    <td>{{ n.follow_up_on ? (n.follow_up_on | date: 'dd.MM.yyyy') : '' }}</td>
                    <td class="text-body-secondary">{{ n.by }}</td>
                  </tr>
                }
              </tbody>
            </table>
          </div>
        } @else {
          <p class="small text-body-secondary">Noch kein Kontakt eingetragen.</p>
        }

        @if (!closed() && !formOpen()) {
          <button type="button" class="btn btn-outline-primary" (click)="openForm()">Kontakt eintragen</button>
        } @else if (!closed()) {
          <form [formGroup]="form" (ngSubmit)="save()" [(appFormErrors)]="fieldError" [submitted]="submitted()" novalidate>
            <div class="row g-2">
              <div class="col-12"><div class="section-title fs-4">Kontakt eintragen</div></div>
              <div class="col-12 col-lg-4">
                <label class="form-label" for="ct_date">Datum <span class="text-danger">*</span></label>
                <input type="date" class="form-control" id="ct_date" formControlName="contacted_on" [class.is-invalid]="invalid('contacted_on')" />
                <div class="invalid-feedback">{{ fieldError()['contacted_on'] || 'Bitte das Datum angeben.' }}</div>
              </div>
              <div class="col-12 col-lg-4">
                <label class="form-label" for="ct_channel">Wie</label>
                <select class="form-select" id="ct_channel" formControlName="channel">
                  @for (c of r.channels; track c.value) { <option [value]="c.value">{{ c.label }}</option> }
                </select>
              </div>
              <div class="col-12 col-lg-4">
                <label class="form-label" for="ct_result">Ergebnis</label>
                <select class="form-select" id="ct_result" formControlName="result">
                  @for (c of r.results; track c.value) { <option [value]="c.value">{{ c.label }}</option> }
                </select>
              </div>
              @if (form.controls.result.value === 'offen') {
                <div class="col-12 col-lg-4">
                  <label class="form-label" for="ct_follow">Nachfassen am</label>
                  <input type="date" class="form-control" id="ct_follow" formControlName="follow_up_on" [class.is-invalid]="!!fieldError()['follow_up_on']" />
                  <div class="invalid-feedback">{{ fieldError()['follow_up_on'] }}</div>
                  <div class="form-text">Leer lassen: in {{ r.follow_up_days }} Tagen.</div>
                </div>
              }
              <div class="col-12">
                <label class="form-label" for="ct_note">Notiz</label>
                <input class="form-control" id="ct_note" formControlName="note" maxlength="500" />
              </div>
            </div>
            <div class="form-bar-static mt-3 d-flex gap-2">
              <button type="submit" class="btn btn-primary" [disabled]="saving()">Eintragen</button>
              <button type="button" class="btn btn-outline-secondary" (click)="formOpen.set(false)">Abbrechen</button>
            </div>
          </form>
        }
      }
    </div>
  `,
})
export class DocumentContactsComponent implements OnInit {
  private api = inject(DocumentService);
  private fb = inject(FormBuilder);

  documentId = input.required<string>();
  /** Warum nichts mehr einzutragen ist (Angebot ersetzt, Auftrag bestätigt): Die Einträge bleiben zu lesen, die Taste fehlt. */
  closed = input<string | null>(null);
  /** Nach jedem Eintrag: Die Seite weiß, dass sich der Stand des Vorgangs geändert haben kann. */
  changed = output<void>();

  data = signal<ContactsResponse | null>(null);
  saving = signal(false);
  formOpen = signal(false);
  submitted = signal(false);
  message = signal<{ ok: boolean; text: string } | null>(null);
  fieldError = signal<Record<string, string>>({});

  form = this.fb.nonNullable.group({
    contacted_on: [this.today(), Validators.required],
    channel: ['telefon'],
    result: ['offen'],
    note: [''],
    follow_up_on: [''],
  });

  ngOnInit() {
    this.api.contacts(this.documentId()).subscribe({
      next: (r) => this.data.set(r),
      error: (e: HttpErrorResponse) => this.message.set({ ok: false, text: httpErrorText(e, 'Die Kontakte konnten nicht geladen werden.') }),
    });
  }

  private today(): string {
    return new Date().toLocaleDateString('sv-SE');
  }

  latest(): ContactNote | null {
    return this.data()?.notes[0] ?? null;
  }

  label(list: { value: string; label: string }[], value: string): string {
    return list.find((x) => x.value === value)?.label ?? value;
  }

  openForm() {
    this.form.reset({ contacted_on: this.today(), channel: 'telefon', result: 'offen', note: '', follow_up_on: '' });
    this.fieldError.set({});
    this.submitted.set(false);
    this.message.set(null);
    this.formOpen.set(true);
  }

  invalid(name: 'contacted_on'): boolean {
    return (this.submitted() && this.form.controls[name].invalid) || !!this.fieldError()[name];
  }

  save() {
    this.submitted.set(true);
    this.fieldError.set({});
    if (this.form.invalid) return;
    const v = this.form.getRawValue();
    this.saving.set(true);
    this.api
      .addContact(this.documentId(), {
        contacted_on: v.contacted_on,
        channel: v.channel,
        result: v.result,
        note: v.note.trim() || null,
        follow_up_on: v.result === 'offen' && v.follow_up_on ? v.follow_up_on : null,
      })
      .subscribe({
        next: (r) => {
          this.saving.set(false);
          this.data.set(r);
          this.formOpen.set(false);
          this.message.set({ ok: true, text: 'Kontakt eingetragen.' });
          this.changed.emit();
        },
        error: (e: HttpErrorResponse) => {
          this.saving.set(false);
          const fe = fieldErrors(e);
          this.fieldError.set(fe);
          if (Object.keys(fe).length === 0 || fe['document']) this.message.set({ ok: false, text: httpErrorText(e, 'Der Kontakt konnte nicht eingetragen werden.') });
        },
      });
  }
}
