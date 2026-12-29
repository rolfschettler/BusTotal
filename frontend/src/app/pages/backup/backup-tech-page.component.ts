import { HttpErrorResponse } from '@angular/common/http';
import { Component, computed, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { ConfirmService } from '../../core/confirm.service';
import { httpErrorText } from '../../core/http-error';
import { LeaveCheck } from '../../core/unsaved.guard';
import { HelpLinkComponent } from '../../help/help-link.component';
import { BackupDialogService } from './backup-dialog.component';
import { BackupFolderService } from './backup-folder.service';
import { dateText, fileSize, whenText } from './backup-text';
import { Backup, BackupService, CONFIRM_WORD, SystemStatus } from './backup.service';
import { FolderError, folderErrorText } from '../../core/folder-access';
import { RestoreTasks } from './restore-task.service';

/** Laufende Aktion; währenddessen sind alle Tasten der Seite gesperrt. */
type Busy = 'create' | 'download' | 'maintenance' | 'restore' | 'update';

/**
 * „Weitere Sicherungen“, Unterseite der Datensicherung (docs/DATENSICHERUNG.md, Abschnitt 5): Sicherungen auf dem Server, Stand
 * von Programm und Datenbank, Sperre nach einem abgebrochenen Vorgang. Im Alltag nicht nötig. Nur für Administratoren.
 */
@Component({
  selector: 'app-backup-tech-page',
  host: { class: 'form-page form-page-record' },
  imports: [RouterLink, HelpLinkComponent],
  templateUrl: './backup-tech-page.component.html',
})
export class BackupTechPageComponent implements LeaveCheck {
  private api = inject(BackupService);
  private confirm = inject(ConfirmService);
  private restores = inject(RestoreTasks);
  private folders = inject(BackupFolderService);
  private dialog = inject(BackupDialogService);

  readonly backups = signal<Backup[]>([]);
  readonly status = signal<SystemStatus | null>(null);
  readonly loaded = signal(false);
  readonly listError = signal<string | null>(null);
  readonly error = signal<string | null>(null);
  readonly message = signal<string | null>(null);
  readonly busy = signal<Busy | null>(null);

  readonly when = whenText;
  readonly day = dateText;
  readonly size = fileSize;

  readonly countText = computed(() => {
    const n = this.backups().length;
    return n === 1 ? '1 Sicherung' : `${n} Sicherungen`;
  });
  readonly pendingText = computed(() => {
    const n = this.status()?.migrations.pending.length ?? 0;
    return n === 1 ? '1 Änderung steht aus' : `${n} Änderungen stehen aus`;
  });

  constructor() {
    void this.load();
  }

  /** Während des Wiederherstellens bleibt man hier: Sonst ginge das Ergebnis verloren. */
  canLeave(): boolean {
    return !this.dialog.running();
  }

  async load(): Promise<void> {
    this.listError.set(null);
    try {
      const [list, status] = await Promise.all([this.api.list(), this.api.status()]);
      this.backups.set(list);
      this.status.set(status);
    } catch (err) {
      this.listError.set(httpErrorText(err as HttpErrorResponse, 'Die Sicherungen konnten nicht geladen werden.'));
    } finally {
      this.loaded.set(true);
    }
  }

  async restore(b: Backup): Promise<void> {
    const count = (key: string, one: string, many: string) => {
      const n = b.counts[key] ?? 0;
      return `${n} ${n === 1 ? one : many}`;
    };
    await this.run(
      'restore',
      async () => {
        const task = await this.restores.task({
          created_at: b.created_at,
          content: `alle Daten (${count('customers', 'Kunde', 'Kunden')}, ${count('documents', 'Beleg', 'Belege')}, ${count('users', 'Benutzer', 'Benutzer')})`,
          restore: () => this.api.restore(b.name, CONFIRM_WORD),
        });
        this.dialog.open({
          ...task,
          failed: async (err) => {
            const text = await task.failed(err);
            await this.load();
            return text;
          },
        });
      },
      'Das Wiederherstellen konnte nicht vorbereitet werden.',
    );
  }

  async create(): Promise<void> {
    await this.run(
      'create',
      async () => {
        const b = await this.api.create();
        this.message.set(`Die Daten vom ${whenText(b.created_at)} sind auf dem Server gesichert (${fileSize(b.size)}). An den Daten selbst wurde nichts geändert.`);
        await this.load();
      },
      'Die Sicherung konnte nicht erstellt werden.',
    );
  }

  /** Erst erklären, dann auswählen: Das Auswahlfenster des Browsers sagt nicht, welche Datei gemeint ist. */
  async upload(): Promise<void> {
    // Nur der gemerkte Ordner zählt; lesen muss ihn das Programm dafür nicht dürfen.
    await this.folders.resume().catch(() => false);
    const folder = this.folders.folder()?.name;
    const limit = this.status()?.upload_limit;
    this.error.set(null);
    this.message.set(null);
    this.dialog.open({
      ask: {
        title: 'Sicherung von diesem PC hochladen?',
        facts: [
          'Das ist nur nötig, wenn eine Sicherung nicht mehr in der Liste steht. Stände aus Ihrem Sicherungsordner stellen Sie einfacher auf der Seite Datensicherung wieder her.',
          ...(folder
            ? [`Die Dateiauswahl beginnt in Ihrem Sicherungsordner „${folder}“. Öffnen Sie dort „versionen“, dann den gewünschten Tag, und wählen Sie „datenbank.zip“.`]
            : []),
          'Mit „Herunterladen“ gespeicherte Sicherungen beginnen mit „sicherung-“ und liegen meist im Ordner „Downloads“.',
          'Die Sicherung kommt nur in die Liste. An den Daten ändert sich nichts.',
        ],
        confirmLabel: 'Datei auswählen …',
        file: '.zip',
        pick: this.folders.supported ? () => this.folders.pickZip() : undefined,
      },
      running: {
        title: 'Sicherung wird hochgeladen',
        hint: 'Bitte das Fenster geöffnet lassen.',
        progress: () => 'Die Datei wird übertragen und geprüft …',
      },
      run: async (_signal, file) => {
        if (!file) throw new FolderError('Es wurde keine Datei ausgewählt.');
        if (limit && file.size > limit) {
          throw new FolderError(`„${file.name}“ ist mit ${fileSize(file.size)} zu groß. Möglich sind ${fileSize(limit)}. Bitte an den Betreiber wenden.`);
        }
        const b = await this.api.upload(file);
        await this.load();
        return {
          title: 'Sicherung ist hochgeladen',
          facts: [
            `Sie enthält die Daten vom ${whenText(b.created_at)} und steht jetzt in der Liste.`,
            'Wiederhergestellt wurde noch nichts. Dazu wählen Sie in ihrer Zeile „Wiederherstellen …“.',
          ],
        };
      },
      failed: async (err) => {
        await this.load();
        return {
          title: 'Die Sicherung wurde nicht hochgeladen',
          warnings: [folderErrorText(err) ?? httpErrorText(err instanceof HttpErrorResponse ? err : null, 'Das Hochladen ist fehlgeschlagen.')],
          facts: ['An den Daten wurde nichts geändert.'],
        };
      },
    });
  }

  async download(b: Backup): Promise<void> {
    await this.run('download', () => this.api.download(b.name), 'Das Herunterladen ist fehlgeschlagen.');
  }

  async updateDatabase(): Promise<void> {
    const ok = await this.confirm.ask({
      title: 'Datenbank aktualisieren?',
      message:
        'Die Datenbank wird an das Programm angepasst. Ihre Daten werden vorher automatisch gesichert. Solange ist das Programm für alle anderen in Ihrer Firma kurz gesperrt.',
      confirmLabel: 'Datenbank aktualisieren',
    });
    if (!ok) return;
    let done = false;
    await this.run(
      'update',
      async () => {
        await this.api.updateDatabase();
        done = true;
      },
      'Die Datenbank konnte nicht aktualisiert werden.',
    );
    await this.load();
    if (done) this.message.set('Die Datenbank ist aktualisiert. Die Daten von vorher stehen als neueste Sicherung in der Liste.');
  }

  async maintenanceOff(): Promise<void> {
    const ok = await this.confirm.ask({
      title: 'Sperre aufheben?',
      message:
        'Danach können alle wieder arbeiten. Ist ein Wiederherstellen abgebrochen, sind die Daten vielleicht unvollständig. Stellen Sie dann besser zuerst die neueste Sicherung „Automatisch gesichert, bevor Daten wiederhergestellt wurden“ wieder her.',
      confirmLabel: 'Sperre aufheben',
      danger: true,
    });
    if (!ok) return;
    await this.run(
      'maintenance',
      async () => {
        await this.api.maintenanceOff();
        this.message.set('Die Sperre ist aufgehoben.');
        await this.load();
      },
      'Die Sperre konnte nicht aufgehoben werden.',
    );
  }

  private async run(kind: Busy, action: () => Promise<void>, fallback: string): Promise<void> {
    this.busy.set(kind);
    this.error.set(null);
    this.message.set(null);
    try {
      await action();
    } catch (err) {
      this.error.set(httpErrorText(err instanceof HttpErrorResponse ? err : null, fallback));
    } finally {
      this.busy.set(null);
    }
  }

  /** Adresse des Programms, in dem die Sicherung entstand */
  origin(b: Backup): string {
    if (b.environment === 'local') return 'Lokal';
    try {
      return b.origin ? new URL(b.origin).host : '–';
    } catch {
      return b.origin ?? '–';
    }
  }

  /** Was der Benutzer getan hat: Automatische Sicherungen hat er nur ausgelöst. */
  who(b: Backup, name: string): string {
    if (b.type === 'vor-ruecksicherung') return `Wiederhergestellt hat ${name}`;
    return b.type === 'vor-aktualisierung' ? `Aktualisiert hat ${name}` : `von ${name}`;
  }

  stateText(b: Backup): string {
    return { ok: 'In Ordnung', damaged: 'Beschädigt', foreign: 'Gehört nicht hierher', too_new: 'Zu neu' }[b.status];
  }
}
