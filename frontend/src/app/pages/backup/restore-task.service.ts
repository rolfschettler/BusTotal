import { HttpErrorResponse } from '@angular/common/http';
import { Injectable, inject } from '@angular/core';
import { Router } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { httpErrorText } from '../../core/http-error';
import { DialogOutcome, DialogTask, DialogText } from './backup-dialog.component';
import { documentsText, whenText } from './backup-text';
import { BackupService, CONFIRM_WORD, LostDocument, RestoreResult } from './backup.service';

/** Gesicherter Stand, der wiederhergestellt werden soll. */
export interface RestoreTarget {
  created_at: string | null;
  /** Was zurückgesetzt wird, z. B. „alle Daten (607 Kunden, 3 Benutzer)“ */
  content: string;
  restore: () => Promise<RestoreResult>;
}

/** Texte und Ablauf für „Stand wiederherstellen“, gleich für Stände vom PC und Sicherungen auf dem Server. */
@Injectable({ providedIn: 'root' })
export class RestoreTasks {
  private api = inject(BackupService);
  private auth = inject(AuthService);
  private router = inject(Router);

  /** Fragt zuerst den Server, welche festgeschriebenen Belege der Stand noch nicht enthält. */
  async task(target: RestoreTarget): Promise<DialogTask> {
    const when = whenText(target.created_at);
    const lost = target.created_at
      ? await this.api.lostDocuments(target.created_at).catch(() => null)
      : null;
    return {
      ask: {
        title: `Stand vom ${when} wiederherstellen?`,
        warnings: this.lostWarning(lost),
        facts: [
          `Danach gelten wieder ${target.content} von genau diesem Zeitpunkt.`,
          'Was seitdem eingegeben oder geändert wurde, ist dann nicht mehr enthalten, bei allen Benutzern.',
          'Die jetzigen Daten werden vorher automatisch gesichert. Auch diesen Stand können Sie später wiederherstellen.',
          'Die PDFs festgeschriebener Belege bleiben aufbewahrt. Schon vergebene Belegnummern werden nicht noch einmal benutzt.',
          'Alle Benutzer werden abgemeldet, auch Sie.',
        ],
        confirmLabel: 'Stand wiederherstellen',
        word: CONFIRM_WORD,
      },
      running: {
        title: `Stand vom ${when} wird wiederhergestellt`,
        hint: 'Das kann einige Minuten dauern. Bitte das Fenster geöffnet lassen.',
        progress: () => 'Die jetzigen Daten werden gesichert und dann ersetzt …',
      },
      run: async () => this.done(when, await target.restore()),
      failed: (err) => this.failed(when, err),
    };
  }

  private lostWarning(lost: LostDocument[] | null): string[] {
    if (!lost) {
      return ['Es ließ sich nicht prüfen, ob seitdem Belege festgeschrieben wurden. Diese wären danach nicht mehr im Programm.'];
    }
    if (!lost.length) return [];
    const names = this.names(lost);
    return [
      lost.length === 1
        ? `Seitdem wurde ein Beleg festgeschrieben: ${names}. Er ist danach nicht mehr im Programm. Öffnen und speichern Sie ihn vorher als PDF, wenn der Kunde ihn schon hat.`
        : `Seitdem wurden ${lost.length} Belege festgeschrieben: ${names}. Sie sind danach nicht mehr im Programm. Öffnen und speichern Sie sie vorher als PDF, wenn Kunden sie schon haben.`,
    ];
  }

  /** Alle, nicht nur die ersten: Die Liste gibt es danach nirgends mehr zu sehen. */
  private names(lost: LostDocument[]): string {
    return lost.map((d) => `${d.label} ${d.number}`).join(', ');
  }

  private done(when: string, r: RestoreResult): DialogOutcome {
    const missing = r.documents_missing;
    return {
      title: `Stand vom ${when} ist wiederhergestellt`,
      warnings: [
        ...(missing
          ? [`Auf dem Server fehlen ${documentsText(missing)} dieses Stands. Nach der Anmeldung können Sie sie vom PC zurückholen.`]
          : []),
        ...(r.lost_documents.length
          ? [`Nicht mehr im Programm: ${this.names(r.lost_documents)}.`]
          : []),
      ],
      facts: [
        `Im Programm gelten jetzt wieder die Daten vom ${when}.`,
        ...(missing === 0 ? ['Alle Dokumente dieses Stands sind vorhanden.'] : []),
        'Die Daten von vorhin liegen unter „Weitere Sicherungen“ in der neuesten Zeile „Automatisch gesichert, bevor Daten wiederhergestellt wurden“.',
        'Alle Benutzer sind abgemeldet. Es gelten die Zugänge und Passwörter aus diesem Stand.',
      ],
      closeLabel: 'Zur Anmeldung',
      next: () => {
        this.auth.clear();
        void this.router.navigate(['/login'], {
          queryParams: { wiederhergestellt: 1 },
        });
      },
    };
  }

  /**
   * Ist etwas geändert worden? Das Wiederherstellen schaltet zuerst den Wartungsmodus ein und beendet zuletzt alle
   * Sitzungen. Antwortet der Server noch und ist der Wartungsmodus aus, hat es also gar nicht begonnen.
   */
  private async failed(when: string, err: unknown): Promise<DialogText> {
    const http = err instanceof HttpErrorResponse ? err : null;
    const reason = httpErrorText(http, 'Das Wiederherstellen ist fehlgeschlagen.');
    const disconnected = !!http && [0, 502, 504].includes(http.status);
    const status = await this.api.status().catch(() => null);

    if (status && !status.maintenance) {
      return {
        title: 'Es wurde nichts wiederhergestellt',
        warnings: [reason],
        facts: ['Alle Daten sind unverändert, so wie vorher.'],
      };
    }
    if (status && !disconnected) {
      return {
        title: 'Das Wiederherstellen ist abgebrochen',
        warnings: [reason],
        facts: [
          'Die Daten können jetzt unvollständig sein. Das Programm ist deshalb für alle anderen gesperrt.',
          'So geht es weiter: Unter „Weitere Sicherungen“ die neueste Sicherung „Automatisch gesichert, bevor Daten wiederhergestellt wurden“ wiederherstellen. Sie enthält die Daten von vorhin.',
        ],
      };
    }
    return {
      title: 'Das Ergebnis ist noch nicht bekannt',
      warnings: [reason],
      facts: [
        'Die Verbindung ist unterbrochen. Auf dem Server läuft das Wiederherstellen vielleicht noch.',
        'Bitte nicht noch einmal starten. Laden Sie die Seite in einigen Minuten neu.',
        `Steht dann oben „Daten wiederhergestellt“ mit dem Stand vom ${when}, hat es geklappt.`,
      ],
    };
  }
}
