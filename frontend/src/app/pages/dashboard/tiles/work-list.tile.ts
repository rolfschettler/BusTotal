import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { RouterLink } from '@angular/router';
import { httpErrorText } from '../../../core/http-error';
import { WORK_RANGES, WorkItem, WorkListService, WorkPage, WorkRange, workLink, workQuery, workTarget } from '../../../core/work-list.service';

/** Die eine Liste zum Abarbeiten: Reisen, Fahrten und Belege zusammen, seitenweise. Auswahl und Reihenfolge bestimmt der Server (WorkList). */
@Component({
  selector: 'app-work-list-tile',
  imports: [DatePipe, FormsModule, RouterLink],
  styles: `:host { display: contents; }`,
  template: `
    @if (error(); as e) {
      <div class="alert alert-danger" style="grid-column: 1 / -1" role="alert">{{ e }}</div>
    }
    @if (data(); as d) {
      <div class="card" style="grid-column: 1 / -1">
        <div class="card-header fw-semibold d-flex align-items-center gap-2">
          Was steht an? <span class="badge text-bg-primary">{{ d.total }}</span>
          <label for="work-range" class="ms-auto fw-normal small">Termine der nächsten</label>
          <select id="work-range" class="form-select form-select-sm w-auto" [ngModel]="range()" (ngModelChange)="setRange($event)">
            @for (r of ranges; track r.value) { <option [value]="r.value">{{ r.label }}</option> }
          </select>
        </div>
        <div class="card-body pt-0" style="overflow-x: auto">
          <table class="data-table" style="min-width: 900px">
            <colgroup><col style="width: 130px"><col><col style="width: 24%"><col style="width: 27%"><col style="width: 200px"></colgroup>
            <thead class="visually-hidden"><tr><th>Termin</th><th>Reise, Fahrt oder Beleg</th><th>Kunde</th><th>Was ist zu tun</th><th>Aktion</th></tr></thead>
            <tbody>
              @for (w of d.data; track w.kind + w.id + w.text) {
                <tr>
                  <td>
                    {{ w.date_from ? (w.date_from | date: 'dd.MM.yyyy') : 'Kein Datum' }}
                    @if (w.date_to && w.date_to !== w.date_from) { <div class="small text-body-secondary">bis {{ w.date_to | date: 'dd.MM.yyyy' }}</div> }
                  </td>
                  <td [title]="w.title">
                    <a [routerLink]="target(w)" class="fw-semibold">{{ w.title }}</a>
                    @if (detail(w); as t) { <div class="small text-body-secondary">{{ t }}</div> }
                  </td>
                  <td [title]="w.customer ?? ''">{{ w.customer }}</td>
                  <td [title]="w.text"><span [class.flag]="w.tone" [class.flag-danger]="w.tone === 'danger'" [class.flag-warn]="w.tone === 'warn'">{{ w.text }}</span></td>
                  <td class="text-end">
                    @if (w.action) {
                      <a class="btn btn-sm btn-outline-primary" [routerLink]="link(w)" [queryParams]="query(w)" [fragment]="w.step === 'zahlung' ? 'zahlungen' : undefined" [attr.aria-label]="w.action + ': ' + w.title">{{ w.action }}</a>
                    }
                  </td>
                </tr>
              } @empty {
                <tr><td colspan="5" class="text-body-secondary">Bis {{ d.until | date: 'dd.MM.yyyy' }} steht nichts an, und nichts ist liegen geblieben.</td></tr>
              }
            </tbody>
          </table>
          <div class="d-flex flex-wrap align-items-center column-gap-4 row-gap-2 mt-2 small text-body-secondary">
            @if (d.later) {
              <span>{{ d.later === 1 ? 'Eine weitere Fahrt findet' : d.later + ' weitere Fahrten finden' }} erst nach dem {{ d.until | date: 'dd.MM.yyyy' }} statt. <a routerLink="/fahrtauftraege">Alle Fahrten</a></span>
            }
            @if (d.later_replan; as n) {
              <span><span class="flag flag-danger">{{ n === 1 ? 'Eine davon ist' : n + ' davon sind' }} umzuplanen</span> <a routerLink="/fahrtauftraege" [queryParams]="{ step: 'umplanen' }">Fahrten zum Umplanen</a></span>
            }
            @if (d.later_processes) {
              <span>{{ d.later_processes === 1 ? 'Eine spätere Reise wartet' : d.later_processes + ' spätere Reisen warten' }} auf den Kunden oder den Termin. <a routerLink="/belege">Alle Vorgänge</a></span>
            }
            @if (d.last_page > 1) {
              <button type="button" class="btn btn-sm btn-outline-secondary ms-auto" (click)="load(d.current_page - 1)" [disabled]="d.current_page <= 1">Zurück</button>
              <span>Seite {{ d.current_page }} von {{ d.last_page }}</span>
              <button type="button" class="btn btn-sm btn-outline-secondary" (click)="load(d.current_page + 1)" [disabled]="d.current_page >= d.last_page">Weiter</button>
            }
          </div>
        </div>
      </div>
    }
  `,
})
export class WorkListTileComponent implements OnInit {
  private api = inject(WorkListService);
  data = signal<WorkPage | null>(null);
  error = signal<string | null>(null);
  range = signal<WorkRange>('woche');
  readonly ranges = WORK_RANGES;
  readonly link = workLink;
  readonly query = workQuery;
  readonly target = workTarget;
  private requestNo = 0;

  ngOnInit() {
    this.load(1);
  }

  /** Gilt bis zum Verlassen der Startseite, die Liste beginnt immer mit einer Woche (Vorgabe des Nutzers). */
  setRange(range: WorkRange) {
    this.range.set(range);
    this.load(1);
  }

  load(page: number) {
    const request = ++this.requestNo;
    this.api.page(page, this.range()).subscribe({
      next: (d) => {
        if (request !== this.requestNo) return;
        this.data.set(d);
        this.error.set(null);
      },
      error: (e: HttpErrorResponse) => request === this.requestNo && this.error.set(httpErrorText(e, 'Die Arbeitsliste konnte nicht geladen werden.')),
    });
  }

  detail(w: WorkItem): string {
    return [w.number, w.bus, w.count > 1 ? `${w.count} regelmäßige Fahrten` : ''].filter(Boolean).join(' · ');
  }
}
