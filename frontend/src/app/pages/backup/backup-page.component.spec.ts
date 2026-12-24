import { HttpErrorResponse, provideHttpClient } from '@angular/common/http';
import { provideHttpClientTesting } from '@angular/common/http/testing';
import { ApplicationRef, signal } from '@angular/core';
import { ComponentFixture, TestBed } from '@angular/core/testing';
import { Router, provideRouter } from '@angular/router';
import { NgbModal, NgbModalRef } from '@ng-bootstrap/ng-bootstrap';
import { AuthService } from '../../core/auth.service';
import { BackupFolderService, Cancelled } from './backup-folder.service';
import { BackupPageComponent } from './backup-page.component';
import { ConfirmService } from '../../core/confirm.service';
import { BackupTechPageComponent } from './backup-tech-page.component';
import { BackupService } from './backup.service';

const STATUS = {
  company: 'reisen-nord',
  build: { commit: null, deployed_at: null, label: 'Entwicklung' },
  environment: 'local',
  migrations: { ran: 1, pending: [] },
  maintenance: null,
  upload_limit: 1024,
  last_full_backup_at: '2026-12-19T17:34:00Z',
  last_restored: null,
  documents: {
    count: 2,
    size: 10,
    missing: 0,
    without_entry: 0,
  },
  last_automatic_at: null,
};
const doc = { path: 'belege/1.pdf', size: 1, sha256: 'a'.repeat(64), name: 'a.pdf' };
const VERSION = {
  format: 1,
  dir: '2026-12-19_183410',
  created_at: '2026-12-19T17:34:10Z',
  documents: [doc, doc],
};
const BACKUP = {
  name: 'sicherung-1.zip',
  size: 2048,
  created_at: '2026-12-18T10:00:00Z',
  type: 'manuell',
  type_label: 'Von Hand gesichert',
  origin: null,
  environment: 'local',
  counts: { customers: 607, documents: 12, users: 3 },
  status: 'ok',
  problem: null,
  expires_at: '2027-03-18T10:00:00Z',
};

const RESTORED = { restored: 'x', safety_backup: 'y', migrations_run: [], documents_missing: 0, lost_documents: [] };

describe('Datensicherung: Der Benutzer weiß immer, was gilt', () => {
  const file = new File(['db'], 'datenbank.zip');
  let api: Record<string, jasmine.Spy>;
  let folders: Record<string, unknown>;
  let navigate: jasmine.Spy;
  let clear: jasmine.Spy;
  let fixture: ComponentFixture<unknown>;
  let modal: NgbModalRef;
  let el: HTMLElement;

  beforeEach(() => {
    api = {
      status: jasmine.createSpy().and.resolveTo(STATUS),
      list: jasmine.createSpy().and.resolveTo([BACKUP]),
      restore: jasmine.createSpy().and.resolveTo(RESTORED),
      restoreFile: jasmine.createSpy().and.resolveTo(RESTORED),
      lostDocuments: jasmine.createSpy().and.resolveTo([]),
      upload: jasmine.createSpy().and.resolveTo(BACKUP),
    };
    folders = {
      supported: true,
      progress: signal(null),
      folder: signal({ name: 'testbackup' }),
      resume: async () => true,
      open: async () => true,
      versions: async () => [VERSION],
      database: async () => file,
      save: jasmine.createSpy().and.resolveTo({
        created_at: '2026-12-20T08:00:00Z',
        documents: 2,
        loaded: 1,
        missing: [],
        cleanupFailed: false,
        notReported: false,
      }),
      returnMissing: jasmine.createSpy().and.resolveTo({ returned: 1, unavailable: [] }),
    };
    clear = jasmine.createSpy();
    TestBed.configureTestingModule({
      providers: [
        provideRouter([]),
        provideHttpClient(),
        provideHttpClientTesting(),
        { provide: BackupService, useValue: api },
        { provide: BackupFolderService, useValue: folders },
        { provide: AuthService, useValue: { clear } },
      ],
    });
    const modals = TestBed.inject(NgbModal);
    const open = modals.open.bind(modals);
    spyOn(modals, 'open').and.callFake((content, options) => (modal = open(content, { ...options, animation: false })));
    navigate = spyOn(TestBed.inject(Router), 'navigate').and.resolveTo(true);
  });

  afterEach(async () => {
    TestBed.inject(NgbModal).dismissAll();
    await settle();
  });

  const settle = async () => {
    for (let i = 0; i < 4; i++) {
      await new Promise((resolve) => setTimeout(resolve));
      fixture.detectChanges();
      TestBed.inject(ApplicationRef).tick();
    }
  };
  async function render(page: typeof BackupPageComponent | typeof BackupTechPageComponent) {
    fixture = TestBed.createComponent<unknown>(page);
    el = fixture.nativeElement;
    await settle();
  }
  const dialog = () => document.querySelector<HTMLElement>('ngb-modal-window')!;
  const button = (text: string) =>
    [...(dialog()?.querySelectorAll('button') ?? []), ...el.querySelectorAll('button')].find((b) => b.textContent?.trim() === text)!;
  async function click(text: string) {
    button(text).click();
    await settle();
  }
  async function confirmRestore() {
    await click('Wiederherstellen …');
    await type('WIEDERHERSTELLEN');
    await click('Stand wiederherstellen');
  }
  async function restoreVersion() {
    await render(BackupPageComponent);
    await confirmRestore();
  }
  async function type(text: string) {
    const input = dialog().querySelector<HTMLInputElement>('input.form-control')!;
    input.value = text;
    input.dispatchEvent(new Event('input'));
    await settle();
  }

  it('zeigt je Stand genau eine Taste und keine Technik', async () => {
    await render(BackupPageComponent);
    expect(el.textContent).toContain('Daten und 2 Dokumente');
    expect(
      [...el.querySelectorAll('button')].filter((b) => /Wiederherst/.test(b.textContent!)),
    ).toHaveSize(1);
    expect(el.textContent).not.toContain('.zip');
    expect(dialog()).toBeNull();
  });

  it('fragt im Fenster nach, zeigt das Ergebnis und geht erst danach zur Anmeldung', async () => {
    await render(BackupPageComponent);
    await click('Wiederherstellen …');
    expect(dialog()).not.toBeNull();
    expect(dialog().textContent).toContain('Stand vom 19.12.2026');
    expect(dialog().textContent).toContain('Auch diesen Stand können Sie später wiederherstellen.');
    expect(button('Stand wiederherstellen').disabled).toBe(true);
    expect(api['restoreFile']).not.toHaveBeenCalled();

    await type('wiederherstellen ');
    await click('Stand wiederherstellen');
    expect(api['restoreFile']).toHaveBeenCalledWith(file, 'WIEDERHERSTELLEN');
    expect(dialog().textContent).toContain('ist wiederhergestellt');
    expect(dialog().textContent).toContain('Alle Dokumente dieses Stands sind vorhanden.');
    expect(navigate).not.toHaveBeenCalled();

    await click('Zur Anmeldung');
    expect(clear).toHaveBeenCalled();
    expect(navigate).toHaveBeenCalledWith(['/login'], {
      queryParams: { wiederhergestellt: 1 },
    });
  });

  it('nennt vorher und nachher Belege, die nicht im Stand sind', async () => {
    const lost = [{ number: 'RE-2026-00042', label: 'Rechnung', finalized_at: '2026-12-20T08:00:00Z' }];
    api['lostDocuments'].and.resolveTo(lost);
    api['restoreFile'].and.resolveTo({ ...RESTORED, lost_documents: lost });
    await render(BackupPageComponent);
    await click('Wiederherstellen …');
    expect(api['lostDocuments']).toHaveBeenCalledWith(VERSION.created_at);
    expect(dialog().textContent).toContain('Seitdem wurde ein Beleg festgeschrieben: Rechnung RE-2026-00042.');
    await type('WIEDERHERSTELLEN');
    await click('Stand wiederherstellen');
    expect(dialog().textContent).toContain('Nicht mehr im Programm: Rechnung RE-2026-00042.');
  });

  it('lädt einen zu großen Stand gar nicht erst hoch und sagt, wer hilft', async () => {
    api['status'].and.resolveTo({ ...STATUS, upload_limit: 1 });
    await render(BackupPageComponent);
    await click('Wiederherstellen …');
    expect(dialog()).toBeNull();
    expect(el.textContent).toContain('an den Betreiber wenden');
  });

  it('nennt nach dem Wiederherstellen fehlende Dokumente', async () => {
    api['restoreFile'].and.resolveTo({ ...RESTORED, documents_missing: 3 });
    await restoreVersion();
    expect(dialog().textContent).toContain('Auf dem Server fehlen 3 Dokumente dieses Stands.');
  });

  it('zeigt während des Vorgangs, was läuft, und lässt sich nicht schließen', async () => {
    let finish!: (r: typeof RESTORED) => void;
    api['restoreFile'].and.returnValue(new Promise((resolve) => (finish = resolve)));
    await restoreVersion();
    expect(dialog().textContent).toContain('wird wiederhergestellt');
    expect(dialog().textContent).toContain('Läuft seit');
    expect(dialog().querySelectorAll('button')).toHaveSize(0);
    expect((fixture.componentInstance as BackupPageComponent).canLeave()).toBe(false);
    modal.dismiss(); // Esc-Taste
    await settle();
    expect(dialog()).not.toBeNull();
    finish(RESTORED);
    await settle();
    expect(dialog().textContent).toContain('ist wiederhergestellt');
  });

  it('sagt bei einer Ablehnung, dass nichts geändert wurde', async () => {
    api['restoreFile'].and.rejectWith(
      new HttpErrorResponse({ status: 409, error: { message: 'Die Sicherung ist neuer.' } }),
    );
    await restoreVersion();
    expect(dialog().textContent).toContain('Es wurde nichts wiederhergestellt');
    expect(dialog().textContent).toContain('Die Sicherung ist neuer.');
    expect(dialog().textContent).toContain('Alle Daten sind unverändert');
    await click('Schließen');
    expect(dialog()).toBeNull();
    expect(clear).not.toHaveBeenCalled();
  });

  it('sagt bei einem Abbruch mittendrin, wie es weitergeht', async () => {
    await render(BackupPageComponent);
    api['status'].and.resolveTo({ ...STATUS, maintenance: { reason: 'x', since: 'y' } });
    api['restoreFile'].and.rejectWith(new HttpErrorResponse({ status: 409, error: {} }));
    await confirmRestore();
    expect(dialog().textContent).toContain('unvollständig');
    expect(dialog().textContent).toContain(
      '„Automatisch gesichert, bevor Daten wiederhergestellt wurden“ wiederherstellen',
    );
  });

  it('behauptet bei unterbrochener Verbindung nichts Falsches', async () => {
    await render(BackupPageComponent);
    api['status'].and.rejectWith(new HttpErrorResponse({ status: 0 }));
    api['restoreFile'].and.rejectWith(new HttpErrorResponse({ status: 0 }));
    await confirmRestore();
    expect(dialog().textContent).toContain('Das Ergebnis ist noch nicht bekannt');
    expect(dialog().textContent).not.toContain('unverändert');
  });

  it('nennt vor dem Sichern Ziel und Folgen und danach das Ergebnis', async () => {
    await render(BackupPageComponent);
    await click('Auf diesen PC sichern …');
    expect(dialog().textContent).toContain('alle Daten und 2 Dokumente');
    expect(dialog().textContent).toContain('Ordner „testbackup“');
    expect(folders['save']).not.toHaveBeenCalled();

    await click('Jetzt sichern');
    expect(dialog().textContent).toContain('Stand vom 20.12.2026');
    expect(dialog().textContent).toContain('ist gesichert');
    expect(dialog().textContent).toContain('Neu geladen: 1.');
  });

  it('sagt nach einem Abbruch des Sicherns, dass es keinen neuen Stand gibt', async () => {
    folders['save'] = (stop: AbortSignal) =>
      new Promise((_, reject) => stop.addEventListener('abort', () => reject(new Cancelled())));
    await render(BackupPageComponent);
    await click('Auf diesen PC sichern …');
    await click('Jetzt sichern');
    await click('Abbrechen');
    expect(dialog().textContent).toContain('Es wurde nicht gesichert');
    expect(dialog().textContent).toContain('Es gibt keinen neuen Stand.');
  });

  it('zeigt dauerhaft, dass ein früherer Stand wiederhergestellt wurde', async () => {
    api['status'].and.resolveTo({
      ...STATUS,
      last_restored: { at: '2026-12-20T09:00:00Z', state: '2026-12-18T10:00:00Z' },
    });
    await render(BackupPageComponent);
    expect(el.textContent).toMatch(
      /Daten wiederhergestellt am 20\.12\.2026.*Stand vom 18\.12\.2026/,
    );
  });

  it('bietet fehlende Dokumente nur an, wenn welche fehlen', async () => {
    await render(BackupPageComponent);
    expect(button('Vom PC zurückholen …')).toBeUndefined();

    api['status'].and.resolveTo({
      ...STATUS,
      documents: { ...STATUS.documents, missing: 1 },
    });
    await render(BackupPageComponent);
    expect(el.textContent).toContain('Auf dem Server fehlt 1 Dokument.');
    api['status'].and.resolveTo(STATUS);
    await click('Vom PC zurückholen …');
    await click('Jetzt zurückholen');
    expect(folders['returnMissing']).toHaveBeenCalled();
    expect(dialog().textContent).toContain('1 Dokument zurückgeholt');
    expect(button('Vom PC zurückholen …')).toBeUndefined();
  });

  it('benutzt für Sicherungen auf dem Server dasselbe Fenster', async () => {
    await render(BackupTechPageComponent);
    await click('Wiederherstellen …');
    expect(dialog().textContent).toContain('607 Kunden, 12 Belege, 3 Benutzer');
    expect(dialog().textContent).toContain('Die PDFs festgeschriebener Belege bleiben aufbewahrt.');
    expect(dialog().textContent).not.toContain('keine Dokumente');
    await type('WIEDERHERSTELLEN');
    await click('Stand wiederherstellen');
    expect(api['restore']).toHaveBeenCalledWith(BACKUP.name, 'WIEDERHERSTELLEN');
  });

  describe('Hochladen', () => {
    const picker = () => dialog().querySelector<HTMLInputElement>('input[type=file]')!;
    async function pick(chosen: File) {
      Object.defineProperty(picker(), 'files', { value: [chosen] });
      picker().dispatchEvent(new Event('change'));
      await settle();
    }

    it('erklärt zuerst, welche Datei gemeint ist, und nennt danach das Ergebnis', async () => {
      folders['supported'] = false; // Firefox, Safari: einfache Dateiauswahl
      await render(BackupTechPageComponent);
      await click('Sicherung hochladen …');
      expect(dialog().textContent).toContain('sicherung-“ und liegen meist im Ordner „Downloads“');
      const open = spyOn(picker(), 'click');
      await click('Datei auswählen …');
      expect(open).toHaveBeenCalled();
      expect(api['upload']).not.toHaveBeenCalled();

      await pick(file);
      expect(api['upload']).toHaveBeenCalledWith(file);
      expect(dialog().textContent).toContain('Wiederhergestellt wurde noch nichts.');
    });

    it('beginnt im Sicherungsordner, wenn der Browser das kann', async () => {
      folders['pickZip'] = jasmine.createSpy().and.resolveTo(null);
      await render(BackupTechPageComponent);
      await click('Sicherung hochladen …');
      expect(dialog().textContent).toContain('beginnt in Ihrem Sicherungsordner „testbackup“');
      await click('Datei auswählen …');
      expect(dialog().textContent).toContain('Sicherung von diesem PC hochladen?');
      expect(api['upload']).not.toHaveBeenCalled();

      folders['pickZip'] = jasmine.createSpy().and.resolveTo(file);
      await click('Datei auswählen …');
      expect(api['upload']).toHaveBeenCalledWith(file);
    });

    it('bleibt offen, wenn die Dateiauswahl abgebrochen wird', async () => {
      await render(BackupTechPageComponent);
      await click('Sicherung hochladen …');
      picker().dispatchEvent(new Event('cancel', { bubbles: true }));
      await settle();
      expect(dialog()).not.toBeNull();
    });

    it('sagt bei einer falschen Datei, dass nichts geändert wurde', async () => {
      api['upload'].and.rejectWith(new HttpErrorResponse({ status: 422, error: {} }));
      await render(BackupTechPageComponent);
      await click('Sicherung hochladen …');
      await pick(file);
      expect(dialog().textContent).toContain('Die Sicherung wurde nicht hochgeladen');
      expect(dialog().textContent).toContain('An den Daten wurde nichts geändert.');
    });
  });

  it('sagt, wodurch eine automatische Sicherung entstanden ist', async () => {
    api['list'].and.resolveTo([
      {
        ...BACKUP,
        type: 'vor-ruecksicherung',
        created_by: { name: 'Karl', email: 'k@example.test' },
      },
    ]);
    await render(BackupTechPageComponent);
    expect(el.textContent).toContain('Wiederhergestellt hat Karl');
  });

  it('zeigt Herkunft und Anzahl und sperrt „Datenbank aktualisieren“, wenn nichts offen ist', async () => {
    api['list'].and.resolveTo([BACKUP, { ...BACKUP, name: 'b.zip', environment: 'production', origin: 'https://bus.example.test/x' }]);
    await render(BackupTechPageComponent);
    expect(el.textContent).toContain('2 Sicherungen');
    expect(el.textContent).toContain('Lokal');
    expect(el.textContent).toContain('bus.example.test');
    expect(button('Datenbank aktualisieren').disabled).toBe(true);
    expect(el.textContent).toContain('Gesperrt: Die Datenbank ist aktuell.');
  });

  it('aktualisiert die Datenbank erst nach der Bestätigung', async () => {
    api['status'].and.resolveTo({ ...STATUS, migrations: { ran: 1, pending: ['x'] } });
    api['updateDatabase'] = jasmine.createSpy().and.resolveTo({ migrations_run: ['x'] });
    const ask = spyOn(TestBed.inject(ConfirmService), 'ask').and.resolveTo(false);
    await render(BackupTechPageComponent);
    expect(el.textContent).toContain('1 Änderung steht aus');
    await click('Datenbank aktualisieren');
    expect(api['updateDatabase']).not.toHaveBeenCalled();
    ask.and.resolveTo(true);
    await click('Datenbank aktualisieren');
    expect(api['updateDatabase']).toHaveBeenCalled();
    expect(el.textContent).toContain('Die Datenbank ist aktualisiert.');
  });

  it('sperrt beschädigte Sicherungen mit Grund', async () => {
    api['list'].and.resolveTo([{ ...BACKUP, status: 'damaged', problem: 'Nicht lesbar.' }]);
    await render(BackupTechPageComponent);
    expect(button('Wiederherstellen …').disabled).toBe(true);
    expect(button('Wiederherstellen …').title).toBe('Nicht lesbar.');
  });
});
