import { Page } from '../../testing/page';
import { MailSettings } from '../../core/mail.service';
import { MailSettingsComponent } from './mail-settings.component';

const URL = '/api/settings/mail';
const text = { subject: 'Angebot {nummer}', body: 'Guten Tag' };
const state = (over: Partial<MailSettings> = {}): MailSettings => ({
  from_address: 'info@muster.de', from_name: 'Muster', host: 'smtp.muster.de', port: 465, username: 'info@muster.de', copy_to: 'info@muster.de', signature: 'Gruß', configured: true, mode: 'live', test_to: null,
  templates: { angebot: text, rechnung: text },
  kinds: [{ value: 'angebot', label: 'Angebot', default: text, placeholders: [{ value: 'nummer', label: 'Nummer' }] }, { value: 'rechnung', label: 'Rechnung', default: text, placeholders: [{ value: 'faellig', label: 'Fällig am' }] }], ...over,
});
const open = (s = state()) => Page.open(MailSettingsComponent, { answers: { [URL]: s } });

describe('Einstellungen: E-Mail', () => {
  it('neu: ohne Server und Passwort sind genau diese Felder rot', async () => {
    const p = await open(state({ configured: false, host: '' }));
    await p.type('#m_name', 'Busreisen');
    await p.click('Speichern');
    expect(p.red()).toEqual(['m_host', 'm_pass']);
    p.http.expectNone((r) => r.method === 'PUT');
    await p.type('#m_host', 'smtp.muster.de');
    await p.type('#m_pass', 'test');
    await p.click('Speichern');
    const sent = await p.answer('PUT', URL, state());
    expect([sent.host, sent.password, sent.port]).toEqual(['smtp.muster.de', 'test', 465]);
    expect(p.field('#m_pass').value).toBe('');
  });

  it('Platzhalter landet an der Schreibmarke im zuletzt benutzten Feld', async () => {
    const p = await open();
    const subject = p.field('#mt_subject') as HTMLInputElement;
    subject.focus();
    subject.dispatchEvent(new Event('focus'));
    subject.setSelectionRange(0, 0);
    await p.click('Nummer');
    expect(subject.value).toBe('{nummer}Angebot {nummer}');
    await p.click('Wieder den vorgegebenen Text nehmen');
    expect(subject.value).toBe('Angebot {nummer}');
  });

  it('Fehler im Text einer anderen Mail: Diese Mail wird gezeigt, das Feld ist rot', async () => {
    const p = await open();
    await p.type('#mt_subject', 'Neu');
    await p.click('Speichern');
    await p.answer('PUT', URL, { message: 'x', errors: { 'templates.rechnung.body': ['Diesen Platzhalter gibt es hier nicht.'] } }, 422);
    expect(p.field('#mt_kind').value).toBe('rechnung');
    expect(p.red()).toEqual(['mt_body']);
  });

  it('Testmail erst nach dem Speichern, das Ergebnis steht darunter', async () => {
    const p = await open();
    await p.type('#m_name', 'X');
    await expectAsync(p.click('Testmail senden')).toBeRejected();
    await p.click('Verwerfen');
    await p.click('Testmail senden');
    expect((await p.answer('POST', URL + '/test', { ok: false, message: 'Das Postfach lehnt die Anmeldung ab.' })).to).toBe('info@muster.de');
    expect(p.text()).toContain('Das Postfach lehnt die Anmeldung ab.');
  });

  it('Testmail an eine andere Adresse: nichts zu speichern, ein Tippfehler wird rot', async () => {
    const p = await open();
    await p.type('#m_test', 'ich');
    await p.click('Testmail senden');
    expect(p.red()).toEqual(['m_test']);
    await p.type('#m_test', 'ich@privat.de');
    expect(p.red()).toEqual([]);
    await p.click('Testmail senden');
    expect((await p.answer('POST', URL + '/test', { ok: true, message: 'Verschickt.' })).to).toBe('ich@privat.de');
    expect(p.field('#m_test').value).toBe('ich@privat.de');
  });

  it('Probebetrieb: Die Testadresse des Servers steht fest', async () => {
    const p = await open(state({ mode: 'test', test_to: 'probe@muster.de' }));
    expect([p.field('#m_test').value, p.field('#m_test').disabled]).toEqual(['probe@muster.de', true]);
    await p.click('Testmail senden');
    expect((await p.answer('POST', URL + '/test', { ok: true, message: 'Verschickt.' })).to).toBeNull();
  });

  it('Versand ausgeschaltet: nur die Anmeldung prüfen, kein Empfänger', async () => {
    const p = await open(state({ mode: 'off' }));
    expect(p.text()).not.toContain('Testmail an');
    await p.click('Anmeldung prüfen');
    await p.answer('POST', URL + '/test', { ok: true, message: 'Die Anmeldung klappt.' });
    expect(p.text()).toContain('Die Anmeldung klappt.');
  });
});
