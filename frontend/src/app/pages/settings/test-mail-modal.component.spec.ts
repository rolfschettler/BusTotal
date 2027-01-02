import { NgbActiveModal } from '@ng-bootstrap/ng-bootstrap';
import { Page } from '../../testing/page';
import { TestMailModalComponent } from './test-mail-modal.component';

const URL = '/api/settings/mail/test';

describe('Testmail: Fenster', () => {
  let modal: { close: jasmine.Spy; dismiss: jasmine.Spy };
  const open = async (to = '') => {
    modal = { close: jasmine.createSpy('close'), dismiss: jasmine.createSpy('dismiss') };
    const p = await Page.open(TestMailModalComponent, { providers: [{ provide: NgbActiveModal, useValue: modal }] });
    if (to) await p.type('#test_to', to);
    return p;
  };

  it('ohne oder mit falscher Adresse wird das Feld rot, nichts geht hinaus', async () => {
    const p = await open();
    await p.click('Senden');
    expect(p.red()).toEqual(['test_to']);
    await p.type('#test_to', 'ich');
    await p.click('Senden');
    expect(p.red()).toEqual(['test_to']);
    p.http.expectNone(URL);
  });

  it('sendet an die eingetippte Adresse und schließt mit der Meldung', async () => {
    const p = await open('ich@privat.de');
    await p.click('Senden');
    expect((await p.answer('POST', URL, { ok: true, message: 'Verschickt.' })).to).toBe('ich@privat.de');
    expect(modal.close).toHaveBeenCalledOnceWith('Verschickt.');
  });

  it('klappt es nicht, bleibt das Fenster mit Grund und Adresse offen', async () => {
    const p = await open('ich@privat.de');
    await p.click('Senden');
    await p.answer('POST', URL, { ok: false, message: 'Das Postfach lehnt die Anmeldung ab.' });
    expect(p.text()).toContain('Das Postfach lehnt die Anmeldung ab.');
    expect(p.field('#test_to').value).toBe('ich@privat.de');
    expect(modal.close).not.toHaveBeenCalled();
  });
});
