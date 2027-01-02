import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormBuilder, FormGroup, FormsModule, ReactiveFormsModule, Validators } from '@angular/forms';
import { NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { MailService, MailSettings } from '../../core/mail.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { TestMailModalComponent } from './test-mail-modal.component';

/** Reiter „E-Mail“ (nur Administrator): Postfach der Firma, Kopie an das Archivpostfach und die Texte der Mails. */
@Component({
  selector: 'app-mail-settings',
  imports: [ReactiveFormsModule, FormsModule, FormErrorsDirective, HelpLinkComponent],
  templateUrl: './mail-settings.component.html',
})
export class MailSettingsComponent implements OnInit {
  private api = inject(MailService);
  private fb = inject(FormBuilder);
  private modals = inject(NgbModal);

  state = signal<MailSettings | null>(null);
  message = signal<{ ok: boolean; text: string } | null>(null);
  errors = signal<Record<string, string>>({});
  submitted = signal(false);
  saving = signal(false);
  /** Nach dem Senden der Testmail: wohin sie ging */
  testResult = signal<string | null>(null);

  /** Zu welcher Mail der Text gerade zu sehen ist */
  kind = signal('angebot');
  current = computed(() => this.state()?.kinds.find((k) => k.value === this.kind()) ?? null);
  /** Dorthin setzen die Platzhalter-Tasten ihren Wert: das Feld, in dem zuletzt geschrieben wurde */
  private target: 'subject' | 'body' = 'body';

  form = this.fb.group({
    from_address: ['', [Validators.required, Validators.email]],
    from_name: ['', Validators.required],
    host: ['', Validators.required],
    port: [465, Validators.required],
    username: ['', Validators.required],
    password: [''],
    copy_to: ['', Validators.email],
    signature: [''],
    templates: this.fb.group<Record<string, FormGroup>>({}),
  });

  ngOnInit() {
    this.api.settings().subscribe({
      next: (s) => this.apply(s),
      error: (e: HttpErrorResponse) => this.message.set({ ok: false, text: httpErrorText(e, 'Die Einstellungen konnten nicht geladen werden.') }),
    });
  }

  private apply(s: MailSettings) {
    const texts = this.form.controls.templates;
    for (const k of s.kinds) {
      if (!texts.contains(k.value)) texts.addControl(k.value, this.fb.group({ subject: ['', Validators.required], body: ['', Validators.required] }));
    }
    this.state.set(s);
    this.reset();
  }

  /** Auf den gespeicherten Stand zurück */
  reset() {
    const s = this.state()!;
    this.form.reset({ ...s, password: '' } as never);
    this.submitted.set(false);
    this.errors.set({});
  }

  discard() {
    this.reset();
    this.message.set(null);
  }

  text(): FormGroup {
    return this.form.controls.templates.get(this.kind()) as FormGroup;
  }

  isDefault(): boolean {
    const d = this.current()!.default;
    const t = this.text().value;
    return t.subject === d.subject && t.body === d.body;
  }

  useDefault() {
    this.text().setValue(this.current()!.default);
    this.text().markAsDirty();
  }

  focused(field: 'subject' | 'body') {
    this.target = field;
  }

  /** Platzhalter an der Schreibmarke einsetzen */
  insert(name: string) {
    const field = document.getElementById(`mt_${this.target}`) as HTMLInputElement | HTMLTextAreaElement;
    const control = this.text().get(this.target)!;
    const old = String(control.value ?? '');
    const from = field.selectionStart ?? old.length;
    const value = `{${name}}`;
    control.setValue(old.slice(0, from) + value + old.slice(field.selectionEnd ?? from));
    control.markAsDirty();
    field.focus();
    field.setSelectionRange(from + value.length, from + value.length);
  }

  save() {
    if (this.saving() || !this.state()) return;
    this.submitted.set(true);
    this.testResult.set(null);
    const v = this.form.getRawValue();
    const errors: Record<string, string> = !this.state()!.configured && !v.password ? { password: 'Bitte das Passwort des Postfachs eintragen.' } : {};
    this.errors.set(errors);
    if (this.form.invalid || Object.keys(errors).length) {
      const wrong = this.state()!.kinds.find((k) => this.form.controls.templates.get(k.value)?.invalid);
      if (wrong && this.text().valid) this.kind.set(wrong.value);
      this.message.set({ ok: false, text: 'Bitte die markierten Felder korrigieren.' });
      return;
    }
    this.saving.set(true);
    this.message.set(null);
    this.api.saveSettings({ ...v, port: Number(v.port), password: v.password || null, copy_to: v.copy_to || null }).subscribe({
      next: (s) => {
        this.saving.set(false);
        this.apply(s);
        this.message.set({ ok: true, text: 'Gespeichert. Mit „Testmail senden“ sehen Sie, ob alles klappt.' });
      },
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        const found = fieldErrors(e);
        // Der Fehler steht im Text einer anderen Mail: diese zeigen
        const kind = Object.keys(found).find((k) => k.startsWith('templates.'))?.split('.')[1];
        if (kind) this.kind.set(kind);
        this.errors.set(found);
        this.message.set({ ok: false, text: httpErrorText(e, 'Speichern fehlgeschlagen.') });
      },
    });
  }

  /** Die Adresse wird jedes Mal abgefragt, vorgeschlagen ist die Testadresse aus der .env des Servers */
  async test() {
    this.testResult.set(null);
    this.message.set(null);
    const s = this.state()!;
    this.testResult.set(await TestMailModalComponent.ask(this.modals, s.test_to, s.copy_to));
  }
}
