import { Component, OnInit, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { BackupReminder, DashboardService } from '../../../core/dashboard.service';
import { whenText } from '../../backup/backup-text';

/** Erinnert Administratoren, die Daten auf einen PC zu sichern. Erscheint nur, wenn es fällig ist (7 Tage nach der letzten). */
@Component({
  selector: 'app-backup-tile',
  imports: [RouterLink],
  styles: `:host { display: contents; }`,
  template: `
    @if (data(); as d) {
      @if (d.due) {
        <div class="card">
          <div class="card-header fw-semibold">Daten auf den PC sichern</div>
          <div class="card-body">
            <p>{{ d.last_full_backup_at ? 'Zuletzt gesichert am ' + when(d.last_full_backup_at) + '.' : 'Ihre Daten sind noch nie auf einen PC gesichert.' }}</p>
            <a class="btn btn-sm btn-outline-primary" routerLink="/datensicherung">Zur Datensicherung</a>
          </div>
        </div>
      }
    }
  `,
})
export class BackupTileComponent implements OnInit {
  private api = inject(DashboardService);
  data = signal<BackupReminder | null>(null);
  readonly when = whenText;

  ngOnInit() {
    this.api.backup().subscribe({ next: (d) => this.data.set(d), error: () => {} });
  }
}
