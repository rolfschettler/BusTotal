import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject, signal } from '@angular/core';
import {
  ServerDocument,
  Version,
  VersionDocument,
  VersionFile,
  droppedDocuments,
  isSuspicious,
  isVersionDir,
  keptVersions,
  poolName,
  unusedFiles,
  versionDir,
} from './backup-versions';
import { BackupService } from './backup.service';
import {
  FolderAccess,
  FolderError,
  childDir,
  entryNames,
  readFile,
  sha256,
  writeFile,
} from '../../core/folder-access';

const MARKER = 'sicherung.json';
const VERSIONS = 'versionen';
const POOL = 'dokumente';
const DATABASE = 'datenbank.zip';
const LIST = 'dokumente.json';

/** Gleichzeitige Übertragungen */
const PARALLEL = 4;

/** Wartezeiten vor einem neuen Versuch, wenn die Verbindung kurz weg ist (Millisekunden) */
const RETRY_AFTER = [1000, 4000];

/** Laufender Vorgang; `total` 0: Dauer unbekannt */
export interface FolderProgress {
  text: string;
  done: number;
  total: number;
}

export interface FolderVersion extends Version {
  /** Die Liste der Dokumente ist nicht lesbar. */
  broken?: boolean;
}

export interface SaveResult {
  /** Zeitpunkt des Stands: Beginn der Sicherung, spätere Eingaben sind nicht enthalten */
  created_at: string;
  documents: number;
  /** Neu geladene Dokumente */
  loaded: number;
  /** Namen der Dokumente, die es weder auf dem Server noch im Ordner gibt */
  missing: string[];
  /** Alte Versionen konnten nicht entfernt werden. */
  cleanupFailed: boolean;
  /** Der Server weiß nichts von der Sicherung (Verbindung weg); die Erinnerung auf der Startseite bleibt stehen. */
  notReported: boolean;
}

export interface ReturnResult {
  returned: number;
  /** Namen der Dokumente, die auch im Ordner fehlen oder dort beschädigt sind */
  unavailable: string[];
}

/** Der Benutzer hat abgebrochen. Geladene Dokumente bleiben und werden beim nächsten Mal nicht erneut geladen. */
export class Cancelled extends Error {}

/**
 * Sicherung auf einen PC: Datenbank und Dokumente in einen Ordner, bis zu 7 Versionen (Regeln in `backup-versions.ts`).
 * Jedes Dokument liegt im Ordner nur einmal; geladen wird nur, was dort noch fehlt.
 */
@Injectable({ providedIn: 'root' })
export class BackupFolderService {
  private api = inject(BackupService);
  private access = inject(FolderAccess);

  readonly supported = this.access.supported;
  readonly progress = signal<FolderProgress | null>(null);
  readonly folder = signal<FileSystemDirectoryHandle | null>(null);

  /** Zuletzt benutzten Ordner holen. `true`: Er ist ohne Rückfrage des Browsers lesbar. */
  async resume(): Promise<boolean> {
    if (!this.supported) return false;
    this.folder.set(this.folder() ?? (await this.access.remembered()));
    const folder = this.folder();
    return !!folder && (await this.access.permitted(folder, false));
  }

  /** ZIP-Datei auswählen, beginnend im Sicherungsordner, sonst in „Downloads“; null: abgebrochen. */
  pickZip(): Promise<File | null> {
    return this.access.pickZip(this.folder());
  }

  /** Ordner auswählen; `false`: abgebrochen. */
  async choose(): Promise<boolean> {
    const folder = await this.access.pick();
    if (!folder) return false;
    await this.claim(folder);
    this.folder.set(folder);
    await this.access.remember(folder);
    return true;
  }

  /** Ordner bereit machen, bei Bedarf auswählen oder den Zugriff erlauben lassen. Muss direkt auf einen Klick folgen. */
  async open(): Promise<boolean> {
    const folder = this.folder();
    if (!folder) return this.choose();
    if (!(await this.access.permitted(folder, true))) {
      throw new FolderError('Ohne Zugriff auf den Ordner ist das nicht möglich.');
    }
    await this.claim(folder);
    return true;
  }

  /** Versionen im Ordner, neueste zuerst. */
  async versions(): Promise<FolderVersion[]> {
    return (await this.readVersions()).complete;
  }

  /**
   * Neue Version anlegen.
   *
   * @param confirmDrop fragt nach, wenn auffällig viele Dokumente auf dem Server verschwunden sind
   */
  async save(
    signal: AbortSignal,
    confirmDrop: (dropped: number) => Promise<boolean>,
  ): Promise<SaveResult> {
    try {
      return await this.saveVersion(signal, confirmDrop);
    } finally {
      this.progress.set(null);
    }
  }

  private async saveVersion(
    signal: AbortSignal,
    confirmDrop: (dropped: number) => Promise<boolean>,
  ): Promise<SaveResult> {
    const root = this.root();
    const previous = (await this.readVersions()).complete.find((v) => !v.broken);

    // Zuerst die Datenbank: Was danach hochgeladen wird, steht noch nicht in ihr und muss auch nicht dabei sein.
    this.progress.set({ text: 'Datenbank wird gesichert', done: 0, total: 0 });
    const backup = await this.api.create();
    const database = await this.api.file(backup.name);
    if (database.size !== backup.size) {
      throw new FolderError('Die Datenbanksicherung wurde unvollständig übertragen.');
    }
    const at = new Date(backup.created_at ?? Date.now());
    const documents = await this.api.documents();
    stopIf(signal);

    const dropped = droppedDocuments(previous, documents);
    if (isSuspicious(dropped, previous?.documents.length ?? 0) && !(await confirmDrop(dropped))) {
      throw new Cancelled();
    }

    const pool = await root.getDirectoryHandle(POOL, { create: true });
    const { open, sizes } = await this.compare(pool, documents, signal);
    const unavailable = await this.load(pool, open, signal);
    stopIf(signal);

    this.progress.set({ text: 'Stand wird abgeschlossen', done: 0, total: 0 });
    const list: VersionFile = {
      format: 1,
      created_at: at.toISOString(),
      documents: documents.map((d): VersionDocument => {
        const { path, sha256, name } = d;
        const size = sizes.get(path) ?? d.size;
        return unavailable.has(path)
          ? { path, size, sha256, name, missing: true }
          : { path, size, sha256, name };
      }),
    };
    const parent = await root.getDirectoryHandle(VERSIONS, { create: true });
    const dir = await parent.getDirectoryHandle(versionDir(at), { create: true });
    await writeFile(dir, DATABASE, database);
    await writeFile(dir, LIST, JSON.stringify(list)); // zuletzt: erst damit ist die Version vollständig

    // Ab hier ist der Stand vollständig: Ein Fehler macht ihn nicht mehr ungültig.
    const reported = await this.api
      .saved(documents.length - unavailable.size, unavailable.size)
      .then(
        () => true,
        () => false,
      );

    return {
      created_at: list.created_at,
      notReported: !reported,
      documents: documents.length - unavailable.size,
      loaded: open.filter((d) => !unavailable.has(d.path)).length,
      missing: documents.filter((d) => unavailable.has(d.path)).map((d) => d.name),
      cleanupFailed: !(await this.cleanUp(pool)),
    };
  }

  /** Datenbank einer Version, zum Wiederherstellen. */
  async database(version: FolderVersion): Promise<File> {
    const parent = await this.root().getDirectoryHandle(VERSIONS);
    const file = await readFile(await parent.getDirectoryHandle(version.dir), DATABASE);
    if (!file) throw new FolderError('In dieser Version fehlt die Datenbank.');
    return new File([file], `sicherung-pc-${version.dir}.zip`, { type: 'application/zip' });
  }

  /** Dokumente, die auf dem Server fehlen, aus dem Ordner zurückladen. */
  async returnMissing(signal: AbortSignal): Promise<ReturnResult> {
    this.progress.set({ text: 'Fehlende Dokumente werden gesucht', done: 0, total: 0 });
    try {
      const missing = (await this.api.documents()).filter((d) => d.missing);
      const pool = await childDir(this.root(), POOL);
      const unavailable = new Set<string>();
      await this.each(missing, signal, 'Dokumente werden zurückgeladen', async (d) => {
        const file = pool && (await readFile(pool, poolName(d)));
        if (!file) {
          unavailable.add(d.path);
          return;
        }
        try {
          await this.withRetry(() => this.api.returnDocument(d.path, file));
        } catch (err) {
          const status = err instanceof HttpErrorResponse ? err.status : 0;
          if (status === 409) return; // inzwischen wieder da
          if (status !== 422 && status !== 404) throw err;
          unavailable.add(d.path); // im Ordner beschädigt bzw. inzwischen gelöscht
        }
      });
      stopIf(signal);
      return {
        returned: missing.length - unavailable.size,
        unavailable: missing.filter((d) => unavailable.has(d.path)).map((d) => d.name),
      };
    } finally {
      this.progress.set(null);
    }
  }

  private root(): FileSystemDirectoryHandle {
    const folder = this.folder();
    if (!folder) throw new FolderError('Es ist noch kein Ordner gewählt.');
    return folder;
  }

  /** Gehört der Ordner zu dieser Firma? Ein leerer Ordner bekommt die Kennung, jeder andere wird abgelehnt. */
  private async claim(folder: FileSystemDirectoryHandle): Promise<void> {
    const { company } = await this.api.status();
    const marker = await readFile(folder, MARKER);
    if (!marker) {
      for await (const name of folder.keys()) {
        if (name !== 'desktop.ini') {
          throw new FolderError(
            'Der Ordner ist nicht leer. Bitte einen leeren oder einen schon benutzten Sicherungsordner wählen.',
          );
        }
      }
      await writeFile(
        folder,
        MARKER,
        JSON.stringify({ company, origin: location.origin }, null, 2),
      );
      return;
    }
    let found: { company?: unknown; origin?: unknown } = {};
    try {
      found = JSON.parse(await marker.text()) ?? {};
    } catch {
      // unlesbar: gehört nicht zu uns
    }
    const origin = found.origin;
    if (origin !== location.origin || found.company !== company) {
      throw new FolderError(
        `Der Ordner enthält Sicherungen von ${typeof origin === 'string' && origin !== location.origin ? origin : 'einer anderen Firma'}. Bitte einen eigenen Ordner wählen.`,
      );
    }
  }

  private async readVersions(): Promise<{ complete: FolderVersion[]; incomplete: string[] }> {
    const complete: FolderVersion[] = [];
    const incomplete: string[] = [];
    const parent = await childDir(this.root(), VERSIONS);
    const names = parent ? (await entryNames(parent, 'directory')).filter(isVersionDir) : [];
    for (const dir of names.sort().reverse()) {
      const list = await readFile(await parent!.getDirectoryHandle(dir), LIST);
      if (!list) {
        incomplete.push(dir);
        continue;
      }
      try {
        const version = JSON.parse(await list.text()) as VersionFile;
        if (version.format !== 1 || !Array.isArray(version.documents)) throw new Error();
        complete.push({ ...version, dir });
      } catch {
        const created_at = new Date(`${dir.slice(0, 10)}T12:00:00`).toISOString();
        complete.push({ format: 1, created_at, documents: [], dir, broken: true });
      }
    }
    return { complete, incomplete };
  }

  /** Vergleicht den Ordner mit dem Server. `open`: noch zu laden; `sizes`: tatsächliche Größe vorhandener Dateien. */
  private async compare(
    pool: FileSystemDirectoryHandle,
    documents: ServerDocument[],
    signal: AbortSignal,
  ): Promise<{ open: ServerDocument[]; sizes: Map<string, number> }> {
    const existing = new Set(await entryNames(pool, 'file'));
    const sizes = new Map<string, number>();
    const present = documents.filter((d) => existing.has(poolName(d)));
    await this.each(present, signal, 'Ordner wird geprüft', async (d) => {
      const file = await readFile(pool, poolName(d));
      if (!file) return;
      // Andere Größe oder auf dem Server nicht da: Die Prüfsumme entscheidet, ob die Datei im Ordner die richtige ist.
      if (file.size === d.size || (await sha256(file)) === d.sha256) sizes.set(d.path, file.size);
    });
    return { open: documents.filter((d) => !sizes.has(d.path)), sizes };
  }

  /** Lädt Dokumente in den Ordner. Ergebnis: Pfade, die der Server nicht liefern kann. */
  private async load(
    pool: FileSystemDirectoryHandle,
    documents: ServerDocument[],
    signal: AbortSignal,
  ): Promise<Set<string>> {
    const unavailable = new Set(documents.filter((d) => d.missing).map((d) => d.path));
    const available = documents.filter((d) => !d.missing);
    await this.each(available, signal, 'Dokumente werden geladen', async (d) => {
      let blob: Blob;
      try {
        blob = await this.withRetry(() => this.api.document(d.path));
      } catch (err) {
        // 404: gerade gelöscht, 409: auf dem Server beschädigt. Alles andere bricht ab.
        if (err instanceof HttpErrorResponse && (err.status === 404 || err.status === 409)) {
          unavailable.add(d.path);
          return;
        }
        throw err;
      }
      if ((await sha256(blob)) !== d.sha256) {
        throw new FolderError(
          `„${d.name}“ wurde fehlerhaft übertragen. Bitte die Sicherung noch einmal starten.`,
        );
      }
      await writeFile(pool, poolName(d), blob);
    });
    return unavailable;
  }

  /** Entfernt überzählige und unvollständige Versionen und danach Dokumente, die keine Version mehr nennt. */
  private async cleanUp(pool: FileSystemDirectoryHandle): Promise<boolean> {
    try {
      const { complete, incomplete } = await this.readVersions();
      const kept = keptVersions(complete, new Date());
      const parent = await this.root().getDirectoryHandle(VERSIONS);
      const surplus = complete.filter((v) => !kept.includes(v)).map((v) => v.dir);
      for (const dir of [...surplus, ...incomplete]) {
        await parent.removeEntry(dir, { recursive: true });
      }
      // Eine unlesbare Liste: Welche Dokumente diese Version braucht, ist unbekannt. Dann bleibt alles.
      if (kept.some((v) => v.broken)) return true;
      for (const name of unusedFiles(await entryNames(pool, 'file'), kept)) {
        await pool.removeEntry(name);
      }
      return true;
    } catch {
      return false; // Die neue Version ist trotzdem vollständig; beim nächsten Mal wird erneut aufgeräumt.
    }
  }

  /** Führt `action` für alle Einträge aus, mehrere gleichzeitig. Der erste Fehler hält die übrigen an. */
  private async each<T>(
    items: readonly T[],
    signal: AbortSignal,
    text: string,
    action: (item: T) => Promise<void>,
  ): Promise<void> {
    let next = 0;
    let done = 0;
    let failed = false;
    if (items.length) this.progress.set({ text, done, total: items.length });
    const worker = async () => {
      while (!failed && !signal.aborted && next < items.length) {
        try {
          await action(items[next++]);
        } catch (err) {
          failed = true;
          throw err;
        }
        this.progress.set({ text, done: ++done, total: items.length });
      }
    };
    // Auf alle warten, damit nach einem Fehler nichts mehr im Hintergrund schreibt.
    const results = await Promise.allSettled(Array.from({ length: PARALLEL }, worker));
    const error = results.find((r) => r.status === 'rejected');
    if (error) throw error.reason;
    stopIf(signal);
  }

  private async withRetry<T>(action: () => Promise<T>): Promise<T> {
    for (const wait of RETRY_AFTER) {
      try {
        return await action();
      } catch (err) {
        const offline = err instanceof HttpErrorResponse && [0, 502, 504].includes(err.status);
        if (!offline) throw err;
        await new Promise((resolve) => setTimeout(resolve, wait));
      }
    }
    return action();
  }
}

function stopIf(signal: AbortSignal): void {
  if (signal.aborted) throw new Cancelled();
}
