import { Injectable } from '@angular/core';

/**
 * Zugriff auf einen Ordner des PCs (File System Access API, nur Chrome und Edge am PC).
 * Diese Teile der Schnittstelle fehlen noch in den Typen von TypeScript.
 */
interface PermissionHandle {
  queryPermission(options: { mode: 'readwrite' }): Promise<PermissionState>;
  requestPermission(options: { mode: 'readwrite' }): Promise<PermissionState>;
}
interface PickerWindow {
  showDirectoryPicker?(options: {
    id: string;
    mode: 'readwrite';
  }): Promise<FileSystemDirectoryHandle>;
  showOpenFilePicker?(options: {
    startIn: FileSystemDirectoryHandle | 'downloads';
    types: { description: string; accept: Record<string, string[]> }[];
  }): Promise<FileSystemFileHandle[]>;
}

const DB = 'datensicherung';
const STORE = 'ordner';
/** Wofür der Ordner gewählt wird: Jeder Zweck hat seinen eigenen gemerkten Ordner */
const KEYS = { datensicherung: 'aktuell', 'e-rechnungen': 'e-rechnungen' } as const;
type Purpose = keyof typeof KEYS;

/** Fehler mit einer Meldung, die dem Benutzer so gezeigt wird. */
export class FolderError extends Error {}

/** Der gewählte Ordner; der Browser merkt ihn sich (IndexedDB), die Erlaubnis fragt er bei Bedarf neu ab. */
@Injectable({ providedIn: 'root' })
export class FolderAccess {
  readonly supported = typeof (window as PickerWindow).showDirectoryPicker === 'function';

  /** Öffnet die Ordnerauswahl; null: abgebrochen. Muss direkt auf einen Klick folgen. */
  async pick(purpose: Purpose = 'datensicherung'): Promise<FileSystemDirectoryHandle | null> {
    try {
      return await (window as PickerWindow).showDirectoryPicker!({
        id: purpose,
        mode: 'readwrite',
      });
    } catch (err) {
      if (isDomError(err, 'AbortError')) return null;
      throw err;
    }
  }

  /** Auswahl einer ZIP-Datei, beginnt im Ordner `startIn`; null: abgebrochen. Muss direkt auf einen Klick folgen. */
  async pickZip(startIn: FileSystemDirectoryHandle | null): Promise<File | null> {
    try {
      const [handle] = await (window as PickerWindow).showOpenFilePicker!({
        startIn: startIn ?? 'downloads',
        types: [{ description: 'Sicherung (ZIP)', accept: { 'application/zip': ['.zip'] } }],
      });
      return await handle.getFile();
    } catch (err) {
      if (isDomError(err, 'AbortError')) return null;
      throw err;
    }
  }

  async permitted(folder: FileSystemDirectoryHandle, ask: boolean): Promise<boolean> {
    const handle = folder as unknown as PermissionHandle;
    const options = { mode: 'readwrite' } as const;
    if ((await handle.queryPermission(options)) === 'granted') return true;
    return ask && (await handle.requestPermission(options)) === 'granted';
  }

  async remembered(purpose: Purpose = 'datensicherung'): Promise<FileSystemDirectoryHandle | null> {
    try {
      const found = await this.store('readonly', (s) => s.get(KEYS[purpose]));
      return (found as FileSystemDirectoryHandle | undefined) ?? null;
    } catch {
      return null; // Speicher nicht verfügbar: Ordner beim nächsten Mal neu wählen
    }
  }

  async remember(folder: FileSystemDirectoryHandle, purpose: Purpose = 'datensicherung'): Promise<void> {
    try {
      await this.store('readwrite', (s) => s.put(folder, KEYS[purpose]));
    } catch {
      // siehe remembered()
    }
  }

  async forget(purpose: Purpose): Promise<void> {
    await this.store('readwrite', (s) => s.delete(KEYS[purpose]));
  }

  private store(
    mode: IDBTransactionMode,
    action: (store: IDBObjectStore) => IDBRequest,
  ): Promise<unknown> {
    return new Promise((resolve, reject) => {
      const open = indexedDB.open(DB, 1);
      open.onupgradeneeded = () => open.result.createObjectStore(STORE);
      open.onerror = () => reject(open.error);
      open.onsuccess = () => {
        const db = open.result;
        const transaction = db.transaction(STORE, mode);
        const request = action(transaction.objectStore(STORE));
        transaction.oncomplete = () => {
          db.close();
          resolve(request.result);
        };
        transaction.onerror = () => {
          db.close();
          reject(transaction.error);
        };
      };
    });
  }
}

export function isDomError(err: unknown, name: string): boolean {
  return err instanceof DOMException && err.name === name;
}

/** Verständliche Meldung zu einem Fehler des Dateisystems, oder null. */
export function folderErrorText(err: unknown): string | null {
  if (err instanceof FolderError) return err.message;
  if (!(err instanceof DOMException)) return null;
  switch (err.name) {
    case 'NotAllowedError':
      return 'Der Browser hat keinen Zugriff auf den Ordner. Bitte den Zugriff erlauben.';
    case 'QuotaExceededError':
      return 'Auf dem Laufwerk ist nicht genug Platz.';
    case 'NotFoundError':
      return 'Der Ordner ist nicht erreichbar. Ist das Laufwerk angeschlossen?';
    default:
      return 'Im Ordner konnte nicht geschrieben werden. Bitte noch einmal starten.';
  }
}

/** Unterordner, oder null, wenn es ihn nicht gibt. */
export async function childDir(
  parent: FileSystemDirectoryHandle,
  name: string,
): Promise<FileSystemDirectoryHandle | null> {
  try {
    return await parent.getDirectoryHandle(name);
  } catch (err) {
    if (isDomError(err, 'NotFoundError')) return null;
    throw err;
  }
}

/** Datei lesen, oder null, wenn es sie nicht gibt. */
export async function readFile(dir: FileSystemDirectoryHandle, name: string): Promise<File | null> {
  try {
    return await (await dir.getFileHandle(name)).getFile();
  } catch (err) {
    if (isDomError(err, 'NotFoundError')) return null;
    throw err;
  }
}

/** Schreibt eine Datei ganz oder gar nicht: Sichtbar wird sie erst mit `close()`. */
export async function writeFile(
  dir: FileSystemDirectoryHandle,
  name: string,
  data: Blob | string,
): Promise<void> {
  const stream = await (await dir.getFileHandle(name, { create: true })).createWritable();
  try {
    await stream.write(data);
    await stream.close();
  } catch (err) {
    await stream.abort().catch(() => undefined);
    throw err;
  }
}

/** Namen der Einträge eines Ordners. */
export async function entryNames(
  dir: FileSystemDirectoryHandle,
  kind: FileSystemHandleKind,
): Promise<string[]> {
  const names: string[] = [];
  for await (const [name, handle] of dir.entries()) if (handle.kind === kind) names.push(name);
  return names;
}

export async function sha256(blob: Blob): Promise<string> {
  const hash = await crypto.subtle.digest('SHA-256', await blob.arrayBuffer());
  return [...new Uint8Array(hash)].map((b) => b.toString(16).padStart(2, '0')).join('');
}
