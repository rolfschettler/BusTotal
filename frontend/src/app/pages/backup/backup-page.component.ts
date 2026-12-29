import { HttpErrorResponse } from '@angular/common/http';
import { Component, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { ConfirmService } from '../../core/confirm.service';
import { httpErrorText } from '../../core/http-error';
import { LeaveCheck } from '../../core/unsaved.guard';
import { HelpLinkComponent } from '../../help/help-link.component';
import { BackupDialogService, DialogOutcome, DialogText } from './backup-dialog.component';
import { BackupFolderService, Cancelled, FolderVersion, SaveResult } from './backup-folder.service';
import { documentsText, fileSize, namesText, whenText } from './backup-text';
import { replacedVersions } from './backup-versions';
import { BackupService, CONFIRM_WORD, SystemStatus } from './backup.service';
import { FolderError, folderErrorText } from '../../core/folder-access';
import { RestoreTasks } from './restore-task.service';

/**
 * Datensicherung (docs/DATENSICHERUNG.md): Datenbank und Dokumente in einen Ordner des PCs sichern und einen
 * gesicherten Stand wiederherstellen. Beides läuft im Fenster `BackupDialogComponent`: vorher, Ablauf, Ergebnis.
 * Alles Technische steht auf der Unterseite `BackupTechPageComponent`. Nur für Administratoren.
 */
@Component({
  selector: 'app-backup-page',
  host: { class: 'form-page form-page-record' },
  imports: [RouterLink, HelpLinkComponent],
  templateUrl: './backup-page.component.html',
})
export class BackupPageComponent implements LeaveCheck {
  private api = inject(BackupService);
  readonly folders = inject(BackupFolderService);
  private confirm = inject(ConfirmService);
  private restores = inject(RestoreTasks);
  private dialog = inject(BackupDialogService);

  readonly status = signal<SystemStatus | null>(null);
  readonly error = signal<string | null>(null);
  /** Der Ordner wird geöffnet; alles Weitere läuft im Fenster. */
  readonly busy = signal(false);
  readonly versions = signal<FolderVersion[]>([]);
  /** Der Ordner ist ohne Rückfrage des Browsers lesbar. */
  readonly readable = signal(false);

  readonly unsupported = 'Das geht nur mit Chrome oder Edge am PC, weil nur sie in einen Ordner schreiben können.';
  readonly when = whenText;

  constructor() {
    void this.load();
    void this.resumeFolder();
  }

  /** Solange etwas läuft, bleibt man hier: Sonst ginge das Ergebnis verloren. Abbrechen geht im Fenster. */
  canLeave(): boolean {
    return !this.dialog.running();
  }

  async load(): Promise<void> {
    try {
      this.status.set(await this.api.status());
    } catch (err) {
      this.error.set(httpErrorText(err as HttpErrorResponse, 'Der Stand konnte nicht geladen werden.'));
    }
  }

  /** Ordner vom letzten Mal, sofern der Browser ihn ohne Rückfrage lesen darf. */
  private async resumeFolder(): Promise<void> {
    try {
      if (await this.folders.resume()) await this.readVersions();
    } catch {
      // Laufwerk nicht angeschlossen o. Ä.: „Stände anzeigen“ nennt den Grund.
    }
  }

  private async readVersions(): Promise<void> {
    this.versions.set(await this.folders.versions());
    this.readable.set(true);
  }

  async chooseFolder(): Promise<void> {
    await this.inFolder(async () => {
      if (await this.folders.choose()) await this.readVersions();
    });
  }

  async showVersions(): Promise<void> {
    await this.inFolder(async () => {
      if (await this.folders.open()) await this.readVersions();
    });
  }

  /** Die Datenbank des Stands wird erst nach der Bestätigung hochgeladen. */
  async restore(v: FolderVersion): Promise<void> {
    await this.inFolder(async () => {
      if (!(await this.folders.open())) return;
      const file = await this.folders.database(v);
      const limit = this.status()?.upload_limit;
      if (limit && file.size > limit) {
        throw new FolderError(
          `Dieser Stand ist mit ${fileSize(file.size)} zu groß zum Hochladen (möglich sind ${fileSize(limit)}). Bitte an den Betreiber wenden, er kann ihn wiederherstellen.`,
        );
      }
      const task = await this.restores.task({
        created_at: v.created_at,
        content: 'alle Daten',
        restore: () => this.api.restoreFile(file, CONFIRM_WORD),
      });
      this.dialog.open({ ...task, failed: (err) => this.withReload(task.failed(err)) });
    });
  }

  /** Daten und Dokumente als neuen Stand in den Ordner sichern. */
  async save(): Promise<void> {
    await this.inFolder(async () => {
      if (!(await this.folders.open())) return;
      await Promise.all([this.readVersions(), this.load()]);
      const folder = this.folders.folder()?.name ?? '';
      const before = this.versions();
      const replaced = replacedVersions(before, new Date());
      const count = this.status()?.documents.count;
      this.dialog.open({
        ask: {
          title: 'Jetzt auf diesen PC sichern?',
          facts: [
            `Gesichert werden alle Daten und ${count === undefined ? 'alle Dokumente' : documentsText(count)}, so wie sie jetzt sind.`,
            `Ziel: Ordner „${folder}“ auf diesem PC.`,
            replaced.length
              ? `Danach entfernt das Programm aus dem Ordner: ${this.stands(replaced)}.`
              : 'Alle bisherigen Stände im Ordner bleiben erhalten.',
            'Im Programm ändert sich nichts.',
          ],
          confirmLabel: 'Jetzt sichern',
        },
        running: {
          title: 'Wird auf diesen PC gesichert',
          hint: 'Bitte das Fenster geöffnet lassen.',
          progress: () => this.progressText(),
        },
        cancellable: true,
        run: async (signal) => {
          const r = await this.folders.save(signal, (dropped) => this.confirmDrop(dropped));
          // Gesichert ist gesichert: Lässt sich die Liste gerade nicht lesen, ändert das nichts am Ergebnis.
          await this.withReload(this.readVersions().catch(() => undefined));
          return this.saved(r, folder, before);
        },
        failed: (err) =>
          this.withReload(
            this.transferFailed(err, 'Es wurde nicht gesichert', [
              'Es gibt keinen neuen Stand. Die bisherigen Stände im Ordner sind unverändert.',
              'Im Programm wurde nichts geändert.',
              'Schon geladene Dokumente bleiben im Ordner. Beim nächsten Sichern geht es dort weiter.',
            ]),
          ),
      });
    });
  }

  private saved(r: SaveResult, folder: string, before: FolderVersion[]): DialogOutcome {
    const left = new Set(this.versions().map((v) => v.dir));
    const removed = before.filter((v) => !left.has(v.dir));
    const warnings: string[] = [];
    if (r.missing.length) {
      warnings.push(`Nicht enthalten, weil auf dem Server nicht verfügbar: ${namesText(r.missing)}`);
    }
    if (r.cleanupFailed) {
      warnings.push('Alte Stände ließen sich nicht entfernen. Das holt die nächste Sicherung nach.');
    }
    if (r.notReported) {
      warnings.push('Der Server konnte sich die Sicherung nicht merken. Die Erinnerung auf der Startseite bleibt deshalb stehen.');
    }
    return {
      title: `Stand vom ${whenText(r.created_at)} ist gesichert`,
      warnings,
      facts: [
        `Im Ordner „${folder}“ liegen jetzt alle Daten und ${documentsText(r.documents)} von diesem Zeitpunkt.`,
        `Neu geladen: ${r.loaded}. Alle anderen waren schon im Ordner.`,
        'Eingaben, die während des Sicherns dazukamen, sind erst im nächsten Stand.',
        ...(removed.length ? [`Aus dem Ordner entfernt: ${this.stands(removed)}.`] : []),
      ],
    };
  }

  private confirmDrop(dropped: number): Promise<boolean> {
    return this.confirm.ask({
      title: 'Trotzdem sichern?',
      message: `Auf dem Server gibt es ${dropped} Dokumente des letzten Stands nicht mehr. Haben Sie gerade einen älteren Stand wiederhergestellt, ist das richtig. Sonst sichern Sie nicht und klären zuerst die Ursache. Die bisherigen Stände bleiben erhalten.`,
      confirmLabel: 'Trotzdem sichern',
    });
  }

  async returnMissing(): Promise<void> {
    await this.inFolder(async () => {
      if (!(await this.folders.open())) return;
      await this.readVersions();
      const missing = this.status()?.documents.missing ?? 0;
      this.dialog.open({
        ask: {
          title: 'Fehlende Dokumente vom PC zurückholen?',
          facts: [
            this.missingText(missing),
            `Gesucht wird im Ordner „${this.folders.folder()?.name}“ auf diesem PC.`,
            'Daten und vorhandene Dokumente werden nicht verändert.',
          ],
          confirmLabel: 'Jetzt zurückholen',
        },
        running: {
          title: 'Dokumente werden zurückgeholt',
          hint: 'Bitte das Fenster geöffnet lassen.',
          progress: () => this.progressText(),
        },
        cancellable: true,
        run: async (signal) => {
          const r = await this.withReload(this.folders.returnMissing(signal));
          return {
            title: `${documentsText(r.returned)} zurückgeholt`,
            warnings: r.unavailable.length ? [`Fehlt weiterhin, auch in diesem Ordner: ${namesText(r.unavailable)}`] : [],
            facts: r.unavailable.length
              ? ['Vielleicht liegen diese Dokumente in einem anderen Sicherungsordner.']
              : ['Auf dem Server sind jetzt alle Dokumente vorhanden.'],
          };
        },
        failed: (err) =>
          this.withReload(
            this.transferFailed(err, 'Nicht alle Dokumente sind zurückgeholt', [
              'Schon übertragene Dokumente sind wieder auf dem Server. Der Rest fehlt noch.',
              'Starten Sie noch einmal, dann geht es dort weiter.',
            ]),
          ),
      });
    });
  }

  private transferFailed(err: unknown, title: string, facts: string[]): DialogText {
    const reason = err instanceof Cancelled ? 'Sie haben abgebrochen.' : this.errorText(err, 'Unbekannter Fehler.');
    return { title, warnings: [reason], facts };
  }

  /** Danach zeigt auch die Seite hinter dem Fenster den neuen Stand. */
  private async withReload<T>(work: T | Promise<T>): Promise<T> {
    const result = await work;
    await this.load();
    return result;
  }

  private async inFolder(action: () => Promise<void>): Promise<void> {
    this.busy.set(true);
    this.error.set(null);
    try {
      await action();
    } catch (err) {
      this.error.set(this.errorText(err, 'Der Ordner konnte nicht geöffnet werden.'));
    } finally {
      this.busy.set(false);
    }
  }

  private errorText(err: unknown, fallback: string): string {
    return folderErrorText(err) ?? httpErrorText(err instanceof HttpErrorResponse ? err : null, fallback);
  }

  /** „Stand vom 19.12.2026, 18:34“, mehrere mit „und“ */
  private stands(versions: FolderVersion[]): string {
    return versions.map((v) => `Stand vom ${whenText(v.created_at)}`).join(' und ');
  }

  /** „Daten und 12 Dokumente“ */
  content(v: FolderVersion): string {
    const missing = v.documents.filter((d) => d.missing).length;
    return `Daten und ${documentsText(v.documents.length - missing)}` + (missing ? ` (${missing} nicht verfügbar)` : '');
  }

  missingText(n: number): string {
    return n === 1 ? 'Auf dem Server fehlt 1 Dokument.' : `Auf dem Server fehlen ${n} Dokumente.`;
  }

  /** „Dokumente werden geladen: 120 von 4000 (3 %)“ */
  private progressText(): string | null {
    const p = this.folders.progress();
    if (!p) return null;
    return p.total ? `${p.text}: ${p.done} von ${p.total} (${Math.floor((p.done / p.total) * 100)} %)` : `${p.text} …`;
  }
}
