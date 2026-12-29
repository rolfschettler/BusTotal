import { Injectable, computed, inject, signal } from '@angular/core';
import { saveBlob } from './file-download';
import { FolderAccess, writeFile } from './folder-access';

/**
 * Der Ordner auf diesem PC, in dem E-Rechnungen landen. Der Browser gibt den Pfad nie heraus, nur den Namen, und merkt sich die
 * Wahl je Browser und Firmenadresse. Ohne Wahl, ohne Erlaubnis oder ohne passenden Browser gilt der normale Download.
 */
@Injectable({ providedIn: 'root' })
export class InvoiceFolderService {
  private access = inject(FolderAccess);
  private folder = signal<FileSystemDirectoryHandle | null>(null);
  readonly name = computed(() => this.folder()?.name ?? null);
  readonly supported = this.access.supported;
  /** Die gemerkte Wahl ist geladen */
  private ready = this.access.remembered('e-rechnungen').then((f) => this.folder.set(f));

  /** Ordner wählen und merken; abgebrochen: Es bleibt, wie es war */
  async choose(): Promise<void> {
    const folder = await this.access.pick('e-rechnungen');
    if (!folder) return;
    await this.access.remember(folder, 'e-rechnungen');
    this.folder.set(folder);
  }

  async forget(): Promise<void> {
    await this.access.forget('e-rechnungen');
    this.folder.set(null);
  }

  /** Gleich beim Klick aufrufen, vor dem Warten auf den Server: Der Browser erlaubt seine Rückfrage nur kurz nach einem Klick. */
  async prepare(): Promise<void> {
    await this.ready;
    const folder = this.folder();
    // Abgelehnt oder nicht möglich: save() lädt die Datei dann normal herunter und nennt den Grund
    if (folder) await this.access.permitted(folder, true).catch(() => false);
  }

  /** Datei im Ordner ablegen, sonst normal herunterladen. Liefert den Satz für die Oberfläche: wo die Datei jetzt liegt. */
  async save(blob: Blob, filename: string): Promise<string> {
    const folder = this.folder();
    if (!folder) {
      saveBlob(blob, filename);
      return `${filename} wurde heruntergeladen.`;
    }
    try {
      await writeFile(folder, filename, blob);
      return `${filename} liegt im Ordner „${folder.name}“.`;
    } catch {
      // Ordner gelöscht oder umbenannt, Laufwerk nicht da, Erlaubnis verweigert: Die Datei darf nie verloren gehen
      saveBlob(blob, filename);
      return `${filename} liegt im Download-Ordner, weil der Ordner „${folder.name}“ nicht erreichbar war oder der Zugriff nicht erlaubt wurde. Ändern können Sie den Ordner in den Einstellungen unter „Dieser PC“.`;
    }
  }
}
