import { TestBed } from '@angular/core/testing';
import { ThisPcComponent } from '../pages/settings/this-pc.component';
import { Page } from '../testing/page';
import { InvoiceFolderService } from './invoice-folder.service';

/** Ein echter Ordner im privaten Speicher des Browsers steht für den Ordner auf dem PC */
describe('Ordner für E-Rechnungen', () => {
  const w = window as unknown as { showDirectoryPicker: unknown };
  const original = w.showDirectoryPicker;
  let root: FileSystemDirectoryHandle;
  let dir: FileSystemDirectoryHandle;
  let download: jasmine.Spy;

  beforeEach(async () => {
    root = await navigator.storage.getDirectory();
    dir = await root.getDirectoryHandle('Rechnungen', { create: true });
    w.showDirectoryPicker = async () => dir;
    download = spyOn(HTMLAnchorElement.prototype, 'click');
  });
  afterEach(async () => {
    await TestBed.inject(InvoiceFolderService).forget();
    w.showDirectoryPicker = original;
    await root.removeEntry('Rechnungen', { recursive: true }).catch(() => undefined);
  });

  it('einmal in den Einstellungen gewählt: gilt auch nach dem Neustart, die Datei liegt ohne Download dort', async () => {
    const p = await Page.open(ThisPcComponent, {});
    expect(p.text()).toContain('Download-Ordner');
    await p.click('Ordner wählen …');
    await p.settle(30);
    expect(p.text()).toContain('im Ordner Rechnungen');

    TestBed.resetTestingModule();
    const s = TestBed.inject(InvoiceFolderService);
    await s.prepare();
    expect(s.name()).toBe('Rechnungen');
    expect(await s.save(new Blob(['<xml/>']), 'RE-1.xml')).toBe('RE-1.xml liegt im Ordner „Rechnungen“.');
    expect(await (await (await dir.getFileHandle('RE-1.xml')).getFile()).text()).toBe('<xml/>');
    expect(download).not.toHaveBeenCalled();
  });

  it('Ordner nicht mehr da: normaler Download, der Satz nennt Grund und Lösung', async () => {
    const s = TestBed.inject(InvoiceFolderService);
    await s.choose();
    await root.removeEntry('Rechnungen', { recursive: true });
    const text = await s.save(new Blob(['x']), 'RE-1.xml');
    expect(download).toHaveBeenCalledTimes(1);
    expect(text).toContain('Download-Ordner');
    expect(text).toContain('Dieser PC');
  });

  it('Auswahl abgebrochen: nichts ändert sich, keine Fehlermeldung', async () => {
    w.showDirectoryPicker = () => Promise.reject(new DOMException('', 'AbortError'));
    const p = await Page.open(ThisPcComponent, {});
    await p.click('Ordner wählen …');
    expect(p.root.querySelector('.alert')).toBeNull();
    expect(p.text()).toContain('Download-Ordner');
  });

  it('zurück zum Download-Ordner', async () => {
    const p = await Page.open(ThisPcComponent, {});
    await p.click('Ordner wählen …');
    await p.settle(30);
    await p.click('Wieder Download-Ordner verwenden');
    await p.settle(30);
    expect(p.text()).toContain('Download-Ordner des Browsers');
    expect(TestBed.inject(InvoiceFolderService).name()).toBeNull();
  });
});
