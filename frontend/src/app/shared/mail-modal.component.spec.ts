import { Router } from '@angular/router';
import { TestBed } from '@angular/core/testing';
import { NgbActiveModal } from '@ng-bootstrap/ng-bootstrap';
import { MailDraft } from '../core/mail.service';
import { PrintPreviewService } from '../core/print-preview.service';
import { Page } from '../testing/page';
import { MailModalComponent } from './mail-modal.component';

const URL = '/api/documents/d1/mail';
const draft = (over: Partial<MailDraft> = {}): MailDraft => ({
  status: 'ready', can_setup: true, mode: 'live', test_to: null, copy_to: 'archiv@muster.de', last: null, subject: 'Rechnung RE-1', body: 'Guten Tag,\n\nhier die Rechnung.', to: 'info@schule.de',
  greeting: 'Guten Tag,', recipients: [{ email: 'info@schule.de', label: 'Schule', greeting: 'Guten Tag,' }, { email: 'huber@schule.de', label: 'Eva Huber', greeting: 'Guten Tag Frau Huber,' }],
  attachments: [{ name: 'Rechnung-RE-1.pdf', kind: 'pdf' }], format: { label: 'PDF', note: 'Nur zum Lesen, ohne E-Rechnung.' }, save_to: null, note: null, ...over,
});

describe('E-Mail senden: Fenster', () => {
  let modal: { close: jasmine.Spy; dismiss: jasmine.Spy };
  const open = async (d = draft()) => {
    modal = { close: jasmine.createSpy('close'), dismiss: jasmine.createSpy('dismiss') };
    const p = await Page.open(MailModalComponent, { providers: [{ provide: NgbActiveModal, useValue: modal }] });
    p.fixture.componentInstance.show({ kind: 'documents', id: 'd1' }, 'Rechnung RE-1');
    await p.answer('GET', URL, d);
    return p;
  };

  it('ist ausgefüllt, nennt die Kopie und sendet mit einem Klick', async () => {
    const p = await open();
    expect(p.field('#mail_to').value).toBe('info@schule.de');
    expect(p.text()).toContain('Verschickt wird: PDF');
    expect(p.text()).toContain('Nur zum Lesen, ohne E-Rechnung.');
    expect(p.text()).toContain('Eine Kopie geht an archiv@muster.de, der Empfänger sieht das nicht.');
    await p.click('Senden');
    const sent = await p.answer('POST', URL, { message: 'ok', mails: [] });
    expect([sent.to, sent.subject, sent.save_address]).toEqual(['info@schule.de', 'Rechnung RE-1', false]);
    expect(modal.close).toHaveBeenCalledOnceWith({ mails: [], text: 'E-Mail verschickt an info@schule.de.' });
  });

  it('anderer Empfänger bekommt seine Anrede, eine selbst geschriebene bleibt stehen', async () => {
    const p = await open();
    await p.click('Eva Huber');
    expect(p.field('#mail_to').value).toBe('huber@schule.de');
    expect(p.field('#mail_body').value).toBe('Guten Tag Frau Huber,\n\nhier die Rechnung.');
    await p.type('#mail_body', 'Liebe Eva,');
    await p.click('Schule');
    expect(p.field('#mail_body').value).toBe('Liebe Eva,');
  });

  it('ohne Adresse oder mit Tippfehler: Feld rot, nichts geht hinaus', async () => {
    const p = await open(draft({ to: '', recipients: [], save_to: 'Beim Kunden speichern' }));
    await p.click('Senden');
    expect(p.red()).toEqual(['mail_to']);
    await p.type('#mail_to', 'info@schule.de, chef');
    await p.click('Senden');
    expect(p.text()).toContain('„chef“ ist keine gültige E-Mail-Adresse.');
    p.http.expectNone((r) => r.method === 'POST');
    await p.type('#mail_to', 'neu@schule.de');
    await p.click('Senden');
    expect((await p.answer('POST', URL, { message: 'ok', mails: [] })).save_address).toBeTrue();
  });

  it('Fehler: Das Fenster bleibt mit allen Eingaben offen; ohne Antwort gilt dieselbe Kennung, sonst eine neue', async () => {
    const p = await open();
    await p.type('#mail_subject', 'Mein Betreff');
    await p.click('Senden');
    const first = await p.answer('POST', URL, null, 504);
    await p.click('Senden');
    const second = await p.answer('POST', URL, { message: 'Das Postfach lehnt die Anmeldung ab.', unclear: false }, 424);
    expect(second.request_id).toBe(first.request_id);
    expect(p.text()).toContain('Das Postfach lehnt die Anmeldung ab.');
    expect(p.field('#mail_subject').value).toBe('Mein Betreff');
    await p.click('Senden');
    const third = await p.answer('POST', URL, { message: 'Es ist unklar.', unclear: true }, 424);
    expect(third.request_id).not.toBe(second.request_id);
    await p.click('Trotzdem noch einmal senden');
    await p.answer('POST', URL, { message: 'ok', mails: [] });
    expect(modal.close).toHaveBeenCalledTimes(1);
  });

  it('nennt den früheren Versand und den Probebetrieb', async () => {
    const p = await open(draft({ mode: 'log', last: { id: 'm', at: '2027-01-05T10:00:00Z', to: ['a@b.de'], subject: '', state: 'gesendet', mode: 'live', error: null, by: null } }));
    expect(p.text()).toContain('Schon verschickt am 05.01.2027');
    expect(p.text()).toContain('Der Empfänger bekommt nichts');
    expect(p.text()).not.toContain('Eine Kopie geht');
  });

  it('ohne Postfach: Der Administrator kommt zur Einrichtung', async () => {
    const p = await open(draft({ status: 'setup' }));
    const go = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
    await p.click('E-Mail einrichten');
    expect(go).toHaveBeenCalledWith(['/einstellungen'], { queryParams: { reiter: 'email' } });
  });

  it('ohne Postfach: Andere lesen, wer hilft', async () => {
    const p = await open(draft({ status: 'setup', can_setup: false }));
    expect(p.text()).toContain('wenden Sie sich an Ihren Administrator');
    expect(p.text()).not.toContain('E-Mail einrichten');
  });

  it('zeigt den Anhang in der Vorschau, nie gleich im Druckdialog', async () => {
    const p = await open();
    const view = spyOn(TestBed.inject(PrintPreviewService), 'open');
    await p.click('Ansehen');
    expect(view.calls.mostRecent().args[0].viewOnly).toBeTrue();
  });
});
