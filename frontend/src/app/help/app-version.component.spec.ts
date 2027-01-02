import { Page } from '../testing/page';
import { AppVersionComponent, versionText } from './app-version.component';

describe('Stand von Programm und Datenbank', () => {
  const open = (state: object) => Page.open(AppVersionComponent, { role: 'disponent', answers: { '/api/database-state': state } });

  it('macht aus der Kennung des Deploys ein lesbares Datum', () => {
    expect(versionText('20270102-131838-a360d91')).toBe('02.01.2027, 13:18 Uhr (a360d91)');
    expect(versionText('20270102-131838-a360d91-geaendert')).toBe('02.01.2027, 13:18 Uhr (a360d91-geaendert)');
    expect(versionText('')).toBe('Entwicklung');
  });

  it('zeigt den Stand der Datenbank', async () => {
    const p = await open({ date: '2027-01-01', current: true });
    expect(p.text()).toContain('Programm: Entwicklung');
    expect(p.text()).toContain('Datenbank: 01.01.2027 (aktuell)');
  });

  it('sagt, wenn die Datenbank nicht zum Programm passt', async () => {
    const p = await open({ date: '2026-12-31', current: false });
    expect(p.text()).toContain('31.12.2026 (nicht aktuell, bitte dem Administrator melden)');
  });
});
