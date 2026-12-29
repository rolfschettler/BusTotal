import { HttpErrorResponse } from '@angular/common/http';
import { TestBed } from '@angular/core/testing';
import { BackupFolderService, Cancelled } from './backup-folder.service';
import {
  ServerDocument,
  isPoolName,
  isSuspicious,
  isVersionDir,
  keptVersions,
  poolName,
  versionDir,
} from './backup-versions';
import { BackupService } from './backup.service';
import { FolderAccess, sha256 } from '../../core/folder-access';

/** Ordner im Speicher mit dem Teil der File System Access API, den die Sicherung benutzt. */
class FakeDir {
  readonly kind = 'directory';
  readonly children = new Map<string, FakeDir | FakeFile>();
  constructor(readonly name: string) {}

  private child<T extends FakeDir | FakeFile>(
    name: string,
    create: boolean | undefined,
    make: () => T,
  ): T {
    if (!this.children.has(name)) {
      if (!create) throw new DOMException('fehlt', 'NotFoundError');
      this.children.set(name, make());
    }
    return this.children.get(name) as T;
  }
  async getDirectoryHandle(name: string, o?: { create?: boolean }): Promise<FakeDir> {
    return this.child(name, o?.create, () => new FakeDir(name));
  }
  async getFileHandle(name: string, o?: { create?: boolean }): Promise<FakeFile> {
    return this.child(name, o?.create, () => new FakeFile(name));
  }
  async removeEntry(name: string): Promise<void> {
    if (!this.children.delete(name)) throw new DOMException('fehlt', 'NotFoundError');
  }
  async *entries(): AsyncGenerator<[string, FakeDir | FakeFile]> {
    yield* [...this.children];
  }
  async *keys(): AsyncGenerator<string> {
    yield* [...this.children.keys()];
  }
  dir(name: string): FakeDir {
    return this.children.get(name) as FakeDir;
  }
  names(name: string): string[] {
    return [...(this.dir(name)?.children.keys() ?? [])].sort();
  }
}

class FakeFile {
  readonly kind = 'file';
  content: Blob = new Blob([]);
  constructor(readonly name: string) {}
  async getFile(): Promise<File> {
    return new File([this.content], this.name);
  }
  async createWritable() {
    let next: Blob = new Blob([]);
    return {
      write: async (data: Blob | string) => void (next = new Blob([data])),
      close: async () => void (this.content = next),
      abort: async () => undefined,
    };
  }
}

/** Server im Speicher: Dokumente nach Pfad */
class FakeApi {
  readonly files = new Map<string, { doc: ServerDocument; content: string | null }>();
  readonly loaded: string[] = [];
  readonly returned: string[] = [];
  saved = jasmine.createSpy('saved').and.resolveTo(undefined);
  /** Fehler beim Abruf eines bestimmten Dokuments */
  failing = new Map<string, number>();

  async add(id: number, content: string): Promise<string> {
    const path = `belege/${id}.pdf`;
    const blob = new Blob([content]);
    const doc = {
      path,
      size: blob.size,
      sha256: await sha256(blob),
      name: `Rechnung ${id}.pdf`,
      missing: false,
    };
    this.files.set(path, { doc, content });
    return path;
  }
  lose(path: string): void {
    const f = this.files.get(path)!;
    f.content = null;
    f.doc = { ...f.doc, missing: true };
  }
  company = 'reisen-nord';
  async status() {
    return { company: this.company };
  }
  async create() {
    return { name: 'sicherung.zip', size: 9 };
  }
  async file() {
    return new Blob(['datenbank']);
  }
  async documents(): Promise<ServerDocument[]> {
    return [...this.files.values()].map((f) => f.doc);
  }
  async document(path: string): Promise<Blob> {
    const status = this.failing.get(path);
    if (status) throw new HttpErrorResponse({ status });
    this.loaded.push(path);
    return new Blob([this.files.get(path)!.content!]);
  }
  async returnDocument(path: string, file: Blob) {
    if ((await sha256(file)) !== this.files.get(path)!.doc.sha256)
      throw new HttpErrorResponse({ status: 422 });
    this.returned.push(path);
  }
}

describe('Sicherung auf den PC: Regeln', () => {
  it('benennt Versionen und Dokumente eindeutig', () => {
    expect(versionDir(new Date(2026, 11, 9, 4, 5, 6))).toBe('2026-12-09_040506');
    expect(isVersionDir('2026-12-09_040506')).toBe(true);
    expect(isVersionDir('Urlaub 2026')).toBe(false);
    const name = poolName({ path: 'belege/2026-5.pdf', sha256: 'a1b2c3d4e5' });
    expect(name).toBe('2026-5--a1b2c3d4.pdf');
    expect(isPoolName(name)).toBe(true);
    expect(isPoolName('Steuer 2026.pdf')).toBe(false);
  });

  it('behält je Tag eine, höchstens 7 und höchstens 90 Tage alte', () => {
    const now = new Date(2026, 11, 19, 15);
    const version = (daysAgo: number, time = '120000') => {
      const at = new Date(2026, 11, 19 - daysAgo, 12);
      return { dir: versionDir(at).slice(0, 11) + time, created_at: at.toISOString() };
    };
    expect(
      keptVersions([version(0, '080000'), version(0, '150000')], now).map((v) => v.dir),
    ).toEqual(['2026-12-19_150000']);
    const many = [0, 1, 2, 3, 4, 5, 6, 7].map((d) => version(d));
    expect(keptVersions(many, now)).toHaveSize(7);
    expect(keptVersions(many, now)).not.toContain(many[7]);
    expect(keptVersions([version(0), version(89), version(91)], now)).toHaveSize(2);
    expect(keptVersions([version(200)], now)).toHaveSize(1); // die letzte bleibt immer
  });

  it('erkennt auffällig viele verschwundene Dokumente', () => {
    expect(isSuspicious(0, 0)).toBe(false);
    expect(isSuspicious(5, 1000)).toBe(false);
    expect(isSuspicious(21, 1000)).toBe(true);
    expect(isSuspicious(3, 10)).toBe(true);
  });
});

describe('Sicherung auf den PC', () => {
  let root: FakeDir;
  let api: FakeApi;
  let service: BackupFolderService;
  const confirmDrop = jasmine.createSpy('confirmDrop');
  const save = (signal = new AbortController().signal) => service.save(signal, confirmDrop);
  const access = {
    supported: true,
    pick: async () => root as unknown as FileSystemDirectoryHandle,
    permitted: async () => true,
    remembered: async () => null,
    remember: async () => undefined,
  };
  const at = (day: number, hour = 12) => jasmine.clock().mockDate(new Date(2026, 11, day, hour));

  beforeEach(async () => {
    jasmine.clock().install();
    at(1);
    confirmDrop.calls.reset();
    confirmDrop.and.resolveTo(true);
    root = new FakeDir('Sicherung');
    api = new FakeApi();
    TestBed.configureTestingModule({
      providers: [
        { provide: BackupService, useValue: api },
        { provide: FolderAccess, useValue: access },
      ],
    });
    service = TestBed.inject(BackupFolderService);
    await service.choose();
  });

  afterEach(() => jasmine.clock().uninstall());

  it('legt Datenbank, Liste und Dokumente ab und lädt später nur Neues', async () => {
    await api.add(1, 'eins');
    await api.add(2, 'zwei');
    expect(await save()).toEqual({
      created_at: new Date(2026, 11, 1, 12).toISOString(),
      documents: 2,
      loaded: 2,
      missing: [],
      cleanupFailed: false,
      notReported: false,
    });
    expect(root.names('dokumente')).toHaveSize(2);
    expect(root.dir('versionen').names('2026-12-01_120000')).toEqual([
      'datenbank.zip',
      'dokumente.json',
    ]);
    expect(api.saved.calls.mostRecent().args).toEqual([2, 0]);

    at(8);
    const third = await api.add(3, 'drei');
    api.loaded.length = 0;
    expect((await save()).loaded).toBe(1);
    expect(api.loaded).toEqual([third]);
    expect((await service.versions()).map((v) => v.documents.length)).toEqual([3, 2]);
    expect(service.progress()).toBeNull();
  });

  it('setzt nach einem Fehler dort fort und lässt alte Versionen unberührt', async () => {
    await api.add(1, 'eins');
    await save();
    at(2);
    const second = await api.add(2, 'zwei');
    const third = await api.add(3, 'drei');
    api.failing.set(third, 500);
    await expectAsync(save()).toBeRejectedWith(jasmine.any(HttpErrorResponse));
    expect(api.saved).toHaveBeenCalledTimes(1);
    expect(root.names('versionen')).toEqual(['2026-12-01_120000']);

    api.failing.clear();
    api.loaded.length = 0;
    await save();
    expect(api.loaded).toContain(third);
    expect(api.loaded.filter((p) => p === second).length).toBeLessThanOrEqual(1);
    expect(root.names('versionen')).toHaveSize(2);
  });

  it('trägt den Zeitpunkt der Datenbanksicherung, nicht das Ende der Übertragung', async () => {
    const began = new Date(2026, 11, 1, 11, 30).toISOString();
    spyOn(api, 'create').and.resolveTo({ name: 'x.zip', size: 9, created_at: began } as never);
    expect((await save()).created_at).toBe(began);
    expect((await service.versions())[0]).toEqual(jasmine.objectContaining({
      dir: '2026-12-01_113000',
      created_at: began,
    }));
  });

  it('gilt auch dann als gesichert, wenn die Meldung an den Server scheitert', async () => {
    api.saved.and.rejectWith(new HttpErrorResponse({ status: 0 }));
    expect((await save()).notReported).toBe(true);
    expect(await service.versions()).toHaveSize(1);
  });

  it('bricht auf Wunsch ab, ohne eine Version anzulegen', async () => {
    await api.add(1, 'eins');
    const controller = new AbortController();
    controller.abort();
    await expectAsync(save(controller.signal)).toBeRejectedWith(jasmine.any(Cancelled));
    expect(root.names('versionen')).toEqual([]);
    expect(api.saved).not.toHaveBeenCalled();
  });

  it('ersetzt die Version desselben Tages und verdrängt ab der achten die älteste', async () => {
    const gone = await api.add(1, 'nur in der ersten Version');
    await api.add(2, 'bleibt');
    for (let day = 1; day <= 7; day++) {
      at(day);
      await save();
      api.files.delete(gone);
    }
    expect(root.names('versionen')).toHaveSize(7);
    expect(root.names('dokumente')).toHaveSize(2); // die erste Version braucht es noch

    at(7, 18);
    await save();
    expect(root.names('versionen')).toHaveSize(7);
    expect(root.names('versionen').at(-1)).toBe('2026-12-07_180000');

    at(8);
    root.dir('dokumente').children.set('Eigene Notiz.txt', new FakeFile('Eigene Notiz.txt'));
    await save();
    expect(root.names('versionen')[0]).toBe('2026-12-02_120000');
    const left = root.names('dokumente');
    expect(left).toHaveSize(2);
    expect(left).toContain('Eigene Notiz.txt');
  });

  it('räumt Reste einer abgebrochenen Version weg', async () => {
    const versions = await root.getDirectoryHandle('versionen', { create: true });
    const rest = await versions.getDirectoryHandle('2026-11-30_120000', { create: true });
    await rest.getFileHandle('datenbank.zip', { create: true });
    expect(await service.versions()).toEqual([]);
    await save();
    expect(root.names('versionen')).toEqual(['2026-12-01_120000']);
  });

  it('entfernt keine Dokumente, solange eine Liste nicht lesbar ist', async () => {
    const gone = await api.add(1, 'eins');
    await save();
    const list = root.dir('versionen').dir('2026-12-01_120000').children.get('dokumente.json');
    (list as FakeFile).content = new Blob(['{kaputt']);
    api.files.delete(gone);
    at(2);
    await save();
    expect((await service.versions())[1].broken).toBe(true);
    expect(root.names('dokumente')).toHaveSize(1);
  });

  it('fragt nach, wenn auffällig viele Dokumente verschwunden sind', async () => {
    await api.add(1, 'eins');
    await api.add(2, 'zwei');
    await save();
    api.files.clear();
    at(2);
    confirmDrop.and.resolveTo(false);
    await expectAsync(save()).toBeRejectedWith(jasmine.any(Cancelled));
    expect(confirmDrop).toHaveBeenCalledWith(2);
    expect(root.names('versionen')).toHaveSize(1);
    expect(root.names('dokumente')).toHaveSize(2);
  });

  it('behält Dokumente, die auf dem Server fehlen, und meldet nur ganz verlorene', async () => {
    const kept = await api.add(1, 'eins');
    await save();
    api.lose(kept);
    const lost = await api.add(2, 'zwei');
    api.lose(lost);
    at(2);
    expect(await save()).toEqual(jasmine.objectContaining({
      documents: 1,
      loaded: 0,
      missing: ['Rechnung 2.pdf'],
      cleanupFailed: false,
    }));
    const [latest] = await service.versions();
    expect(latest.documents.map((d) => !!d.missing)).toEqual([false, true]);
    expect(api.saved.calls.mostRecent().args).toEqual([1, 1]);
  });

  it('lädt fehlende Dokumente zurück, beschädigte nicht', async () => {
    const paths = [await api.add(1, 'eins'), await api.add(2, 'zwei'), await api.add(3, 'drei')];
    await save();
    paths.forEach((p) => api.lose(p));
    const pool = root.dir('dokumente');
    const file = (path: string) =>
      pool.children.get(poolName(api.files.get(path)!.doc)) as FakeFile;
    file(paths[1]).content = new Blob(['verändert']);
    pool.children.delete(file(paths[2]).name);

    const result = await service.returnMissing(new AbortController().signal);
    expect(api.returned).toEqual([paths[0]]);
    expect(result).toEqual({ returned: 1, unavailable: ['Rechnung 2.pdf', 'Rechnung 3.pdf'] });
  });

  it('gibt die Datenbank einer Version zum Hochladen heraus', async () => {
    await save();
    const [version] = await service.versions();
    const file = await service.database(version);
    expect(file.name).toBe('sicherung-pc-2026-12-01_120000.zip');
    expect(await file.text()).toBe('datenbank');
  });

  it('lehnt fremde und schon benutzte Ordner ab', async () => {
    root = new FakeDir('Dokumente');
    await root.getFileHandle('Steuer.pdf', { create: true });
    await expectAsync(service.choose()).toBeRejectedWithError(/nicht leer/);

    root = new FakeDir('Server');
    const marker = await root.getFileHandle('sicherung.json', { create: true });
    marker.content = new Blob(['{"company":"reisen-nord","origin":"https://anderswo.example"}']);
    await expectAsync(service.choose()).toBeRejectedWithError(/anderswo\.example/);
    expect(service.folder()?.name).toBe('Sicherung');
  });

  it('lehnt den Ordner einer anderen Firma ab', async () => {
    api.company = 'andere-firma';
    await expectAsync(service.choose()).toBeRejectedWithError(/einer anderen Firma/);
  });

  it('nimmt eine veränderte Datei gleicher Bedeutung nicht für ein auf dem Server fehlendes Dokument', async () => {
    const path = await api.add(1, 'eins');
    await save();
    api.lose(path);
    const doc = api.files.get(path)!.doc;
    api.files.get(path)!.doc = { ...doc, size: 0 }; // Größe unbekannt, weil die Datei fehlt
    at(2);
    expect((await save()).missing).toEqual([]); // die richtige Datei liegt noch im Ordner

    const file = root.dir('dokumente').children.get(poolName(doc)) as FakeFile;
    file.content = new Blob(['etwas anderes']);
    at(3);
    expect((await save()).missing).toEqual(['Rechnung 1.pdf']);
  });
});
