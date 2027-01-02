import { AppUpdate } from '../core/app-update.service';
import { Page } from '../testing/page';
import { AppVersionComponent, releaseOf } from './app-version.component';

describe('Version von Programm und Datenbank', () => {
  const state = (over: object = {}) => ({ program: '60.11', development: false, database: 60, missing: 0, unknown: 0, ...over });
  const open = (answer: object, loaded = '20270102-131838-60.11-00c2c49') =>
    Page.open(AppVersionComponent, { role: 'disponent', answers: { '/api/version': answer }, providers: [{ provide: AppUpdate, useValue: { loaded } }] });

  it('liest die Version aus der Kennung des Deploys', () => {
    expect(releaseOf('20270102-131838-60.11-00c2c49-geaendert')).toBe('60.11');
    expect(releaseOf('20270102-131838-a360d91')).toBeNull();
    expect(releaseOf('')).toBeNull();
  });

  it('beide Stände stehen da und passen zusammen', async () => {
    const text = (await open(state())).text();
    for (const part of ['Programm: 60.11', 'Datenbank: 60', 'Programm und Datenbank passen zusammen.']) expect(text).toContain(part);
    expect(text).not.toContain('Entwicklung');
  });

  it('in der Entwicklung kommt die Version vom Server', async () => {
    expect((await open(state({ development: true }), '')).text()).toContain('60.11 (in Entwicklung)');
  });

  it('sagt, was nicht passt', async () => {
    const text = (await open(state({ database: 59, missing: 1 }))).text();
    expect(text).toContain('Der Datenbank fehlt 1 Änderung.');
    expect(text).not.toContain('passen zusammen');
  });

  it('Datenbank neuer als das Programm', async () => {
    expect((await open(state({ unknown: 2 }))).text()).toContain('Die Datenbank ist neuer als das Programm.');
  });

  it('Fenster von vor dem Update: zeigt seine eigene Version und rät zum Neuladen', async () => {
    const text = (await open(state({ program: '60.12' }))).text();
    expect(text).toContain('Programm: 60.11');
    expect(text).toContain('Auf dem Server läuft schon 60.12.');
  });
});
