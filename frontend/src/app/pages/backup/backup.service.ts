import { HttpClient } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { firstValueFrom } from 'rxjs';
import { readBlobError, saveBlob } from '../../core/file-download';
import { ServerDocument } from './backup-versions';

/** Eine Sicherung, wie der Server sie beschreibt (BackupService::inspect). */
export interface Backup {
  name: string;
  size: number;
  created_at: string | null;
  type: string | null;
  type_label: string | null;
  origin: string | null;
  environment: string | null;
  app_version: string | null;
  created_by: { name: string; email: string } | null;
  counts: Record<string, number>;
  unknown_migrations: string[];
  pending_after_restore: string[];
  verified: boolean;
  /** `foreign`: gehört zu einer anderen Firma oder stammt nicht von diesem Server */
  status: 'ok' | 'damaged' | 'foreign' | 'too_new';
  problem: string | null;
  /** Wird spätestens an diesem Tag entfernt, früher nach 7 neueren derselben Art */
  expires_at: string;
}

/** Programm- und Datenbankstand (SystemController::status). */
export interface SystemStatus {
  /** Kennung der Firma; steht auch im Sicherungsordner auf dem PC */
  company: string;
  build: { commit: string | null; deployed_at: string | null; label: string };
  environment: string;
  migrations: { ran: number; pending: string[] };
  maintenance: { reason: string; since: string } | null;
  upload_limit: number;
  /** Letzte vollständige Sicherung auf einen PC */
  last_full_backup_at: string | null;
  /** Zuletzt wiederhergestellt: wann und welcher Stand */
  last_restored: { at: string; state: string | null } | null;
  /** Archivierte Belege, E-Rechnungen und Logos auf dem Server */
  documents: {
    count: number;
    size: number;
    /** laut Datenbank vorhanden, Datei fehlt */
    missing: number;
    /** Archivierte Belege, die der heutige Stand nicht kennt (nach dem Wiederherstellen); sie bleiben aufbewahrt */
    without_entry: number;
  };
  last_automatic_at: string | null;
}

/** Festgeschriebener Beleg, der in einem früheren Stand noch nicht enthalten ist */
export interface LostDocument {
  number: string;
  /** Belegart, z. B. „Rechnung“ */
  label: string;
  finalized_at: string;
}

export interface RestoreResult {
  restored: string;
  safety_backup: string | null;
  migrations_run: string[];
  /** So viele Dokumente des Stands fehlen auf dem Server; null: nicht feststellbar */
  documents_missing: number | null;
  /** Vorher festgeschriebene Belege, die der Stand nicht enthält */
  lost_documents: LostDocument[];
}

/** Wort, das zum Wiederherstellen eingetippt werden muss (RestoreService::CONFIRM_WORD). */
export const CONFIRM_WORD = 'WIEDERHERSTELLEN';

@Injectable({ providedIn: 'root' })
export class BackupService {
  private http = inject(HttpClient);

  list(): Promise<Backup[]> {
    return firstValueFrom(this.http.get<{ data: Backup[] }>('/api/backups')).then((r) => r.data);
  }

  status(): Promise<SystemStatus> {
    return firstValueFrom(this.http.get<SystemStatus>('/api/system'));
  }

  /** Sichert die Datenbank auf dem Server. */
  create(): Promise<Backup> {
    return firstValueFrom(this.http.post<Backup>('/api/backups', {}));
  }

  upload(file: File): Promise<Backup> {
    const data = new FormData();
    data.append('file', file);
    return firstValueFrom(this.http.post<Backup>('/api/backups/upload', data));
  }

  file(name: string): Promise<Blob> {
    return this.blob(`/api/backups/${encodeURIComponent(name)}/download`);
  }

  /** Lädt die Datei herunter und speichert sie über den Browser. */
  async download(name: string): Promise<void> {
    saveBlob(await this.file(name), name);
  }

  /** Bestand der Dokumente auf dem Server */
  documents(): Promise<ServerDocument[]> {
    return firstValueFrom(this.http.get<{ data: ServerDocument[] }>('/api/backup-documents')).then(
      (r) => r.data,
    );
  }

  document(path: string): Promise<Blob> {
    return this.blob('/api/backup-documents/file', { path });
  }

  /** Bringt ein Dokument zurück, das auf dem Server fehlt. */
  returnDocument(path: string, file: Blob): Promise<unknown> {
    const data = new FormData();
    data.append('path', path);
    data.append('file', file, path.slice(path.lastIndexOf('/') + 1));
    return firstValueFrom(this.http.post('/api/backup-documents/file', data));
  }

  /** Meldet die vollständige Sicherung auf einen PC. */
  saved(documents: number, missing: number): Promise<unknown> {
    return firstValueFrom(this.http.post('/api/backup-documents/synced', { documents, missing }));
  }

  /** Festgeschriebene Belege, die ein Stand von diesem Zeitpunkt noch nicht enthält */
  lostDocuments(created_at: string): Promise<LostDocument[]> {
    // Zeitzone als „Z“: Ein „+“ in der Adresse käme beim Server als Leerzeichen an.
    const since = new Date(created_at).toISOString();
    return firstValueFrom(
      this.http.get<{ data: LostDocument[] }>('/api/backups/lost-documents', { params: { since } }),
    ).then((r) => r.data);
  }

  restore(name: string, confirm: string): Promise<RestoreResult> {
    return firstValueFrom(
      this.http.post<RestoreResult>(`/api/backups/${encodeURIComponent(name)}/restore`, {
        confirm,
      }),
    );
  }

  /** Stellt einen Stand vom PC wieder her; die Datei bleibt nicht auf dem Server. */
  restoreFile(file: File, confirm: string): Promise<RestoreResult> {
    const data = new FormData();
    data.append('confirm', confirm);
    data.append('file', file);
    return firstValueFrom(this.http.post<RestoreResult>('/api/backups/restore-file', data));
  }

  /** Bringt die Datenbank der Firma auf den Stand des Programms. Der Server sichert vorher. */
  updateDatabase(): Promise<{ migrations_run: string[] }> {
    return firstValueFrom(this.http.post<{ migrations_run: string[] }>('/api/system/update-database', {}));
  }

  maintenanceOff(): Promise<unknown> {
    return firstValueFrom(this.http.post('/api/system/maintenance-off', {}));
  }

  private blob(url: string, params: Record<string, string> = {}): Promise<Blob> {
    return firstValueFrom(this.http.get(url, { params, responseType: 'blob' }).pipe(readBlobError));
  }
}
