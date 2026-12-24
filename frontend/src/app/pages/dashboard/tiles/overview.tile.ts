import { Component, OnInit, inject, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { Process, ProcessOverview, ProcessService } from '../../../core/process.service';
import { processLink } from '../../documents/process-row';

/** Überblick: was ist zu tun, was muss nachgefasst werden (Angebot ohne Antwort, Zahlung überfällig). */
@Component({
  selector: 'app-overview-tile',
  imports: [RouterLink],
  styles: `:host { display: contents; }`,
  template: `
    @if (data(); as o) {
      <div class="card" style="grid-column: 1 / -1">
        <div class="card-header fw-semibold">Überblick</div>
        <div class="card-body">
          <div class="row g-4">
            <div class="col-lg-6">
              <div class="d-flex align-items-baseline justify-content-between mb-2">
                <h2 class="fs-5 mb-0">Zu tun <span class="badge text-bg-primary ms-1">{{ o.counts.todo }}</span></h2>
                <a routerLink="/belege" [queryParams]="{ ansicht: 'zu_tun' }" class="small">Alle anzeigen</a>
              </div>
              @for (p of o.todo; track p.id) {
                <div class="mb-2">
                  <a [routerLink]="link(p)" class="fw-semibold text-decoration-none">{{ name(p) }}</a>
                  <div class="small text-body-secondary">{{ p.attention.todo[0] }}</div>
                </div>
              } @empty {
                <div class="text-body-secondary">Nichts offen. Alles erledigt.</div>
              }
            </div>
            <div class="col-lg-6">
              <div class="d-flex align-items-baseline justify-content-between mb-2">
                <h2 class="fs-5 mb-0">Nachfassen <span class="badge text-bg-warning ms-1">{{ o.counts.follow_up }}</span>
                  @if (o.counts.overdue_payments) { <span class="badge text-bg-danger ms-1">{{ o.counts.overdue_payments }} {{ o.counts.overdue_payments === 1 ? 'Zahlung' : 'Zahlungen' }} überfällig</span> }
                </h2>
                <a routerLink="/belege" [queryParams]="{ ansicht: 'nachfassen' }" class="small">Alle anzeigen</a>
              </div>
              @for (p of o.follow_up; track p.id) {
                <div class="mb-2">
                  <a [routerLink]="link(p)" class="fw-semibold text-decoration-none">{{ name(p) }}</a>
                  <div class="small text-body-secondary">{{ p.attention.follow_up[0].text }}</div>
                </div>
              } @empty {
                <div class="text-body-secondary">Nichts nachzufassen.</div>
              }
            </div>
          </div>
        </div>
      </div>
    }
  `,
})
export class OverviewTileComponent implements OnInit {
  private api = inject(ProcessService);
  data = signal<ProcessOverview | null>(null);

  ngOnInit() {
    this.api.overview().subscribe({ next: (d) => this.data.set(d), error: () => {} });
  }

  link(p: Process) {
    return processLink(p);
  }

  name(p: Process): string {
    const c = p.customer;
    const who = c ? [c.company_name, [c.last_name, c.first_name].filter(Boolean).join(', ')].find(Boolean) : null;
    return [who, p.title].filter(Boolean).join(' · ') || 'Vorgang';
  }
}
