import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, computed, inject, input, output, signal } from '@angular/core';
import { RouterLink } from '@angular/router';
import { ConfirmService } from '../../core/confirm.service';
import { httpErrorText } from '../../core/http-error';
import { TripLeg, TripOrderService } from '../../core/trip-order.service';

/** Was an einer Strecke anders eingeteilt ist als an der gezeigten; leer, wenn alles gleich ist oder der Bus dazwischen nach Hause fährt */
export function legDifference(leg: TripLeg, shown: TripLeg): string {
  if (!leg.in_chain || leg.id === shown.id) return '';
  return [
    leg.vehicle === shown.vehicle ? null : `anderer Bus: ${leg.vehicle ?? 'noch offen'}`,
    leg.driver === shown.driver ? null : `anderer Fahrer: ${leg.driver ?? 'noch offen'}`,
    leg.driver2 === shown.driver2 ? null : leg.driver2 ? `Fahrer 2: ${leg.driver2}` : 'ohne Fahrer 2',
  ].filter(Boolean).join(', ');
}

/**
 * Alle Strecken eines Busses in einer Reise, und dazwischen, wo der Bus bleibt. Hier entscheidet der Disponent, ob die Strecken zusammen oder getrennt
 * eingeteilt werden. Dieselbe Liste steht auf der Plantafel und im Fahrtauftrag.
 */
@Component({
  selector: 'app-trip-line',
  imports: [DatePipe, RouterLink],
  template: `
    @for (leg of line(); track leg.id) {
      <div class="mb-2">
        @if (leg.id === currentId() && !linkCurrent()) { <strong>{{ leg.kind_label }}: {{ leg.title }}</strong> }
        @else { <a [routerLink]="['/fahrtauftraege', leg.id]" title="Fahrtauftrag dieser Strecke öffnen">{{ leg.kind_label }}: {{ leg.title }}</a> }
        <div class="small text-body-secondary">
          {{ leg.date_from ? (leg.date_from | date: 'dd.MM.yyyy') : 'Datum fehlt' }}@if (leg.date_to && leg.date_to !== leg.date_from) { – {{ leg.date_to | date: 'dd.MM.yyyy' }} }
        </div>
        @if (difference(leg); as d) { <div class="small fw-semibold">{{ d }}</div> }
      </div>
      @if (leg.stays_after !== null) {
        <div class="small mb-2 ps-3">
          <i class="bi" [class.bi-geo-alt]="leg.stays_after" [class.bi-house]="!leg.stays_after" aria-hidden="true"></i>
          {{ leg.stays_after ? 'Bus bleibt vor Ort' : 'Bus fährt dazwischen nach Hause' }}
          @if (editable() && leg.stay_editable) {
            <button type="button" class="btn btn-outline-secondary btn-sm d-block mt-1" [disabled]="busy()" (click)="change(leg)">
              {{ leg.stays_after ? 'Bus fährt nach Hause …' : 'Bus bleibt vor Ort …' }}
            </button>
          }
        </div>
      }
    }
    @if (error()) { <div class="alert alert-danger py-2" role="alert">{{ error() }}</div> }
  `,
})
export class TripLineComponent {
  private api = inject(TripOrderService);
  private confirm = inject(ConfirmService);

  line = input.required<TripLeg[]>();
  /** der gerade gezeigte Fahrtauftrag */
  currentId = input.required<string>();
  /** Auf der Plantafel führt auch die gezeigte Strecke zu ihrem Fahrtauftrag */
  linkCurrent = input(false);
  editable = input(false);
  /** Die Strecken sind jetzt anders verbunden: neu laden */
  changed = output<void>();

  busy = signal(false);
  error = signal<string | null>(null);
  private shown = computed(() => this.line().find((l) => l.id === this.currentId()));

  difference(leg: TripLeg): string {
    const shown = this.shown();
    return shown ? legDifference(leg, shown) : '';
  }

  async change(leg: TripLeg) {
    const stays = !leg.stays_after;
    const next = this.line()[this.line().indexOf(leg) + 1];
    const ok = await this.confirm.ask(stays
      ? {
          title: 'Bus bleibt vor Ort',
          message: `Zwischen „${leg.title}“ und „${next.title}“ bleibt der Bus am Ziel. Die Strecken gehören dann zu einer Einteilung.\n\nTragen Sie danach bei „${leg.title}“ die Ankunft am Ziel ein.`,
          confirmLabel: 'Bus bleibt vor Ort',
        }
      : {
          title: 'Bus fährt dazwischen nach Hause',
          message: `Nach „${leg.title}“ fährt der Bus leer nach Hause. „${next.title}“ wird dann für sich eingeteilt, auch mit einem anderen Bus und Fahrer.\n\nTragen Sie danach die Rückkehr und die neue Abfahrt am Betriebshof ein. War die Leerfahrt nicht geplant, sind ihre Kilometer nicht im Preis des Auftrags enthalten.`,
          confirmLabel: 'Bus fährt nach Hause',
        });
    if (!ok) return;
    this.busy.set(true);
    this.error.set(null);
    this.api.setStay(leg.id, stays).subscribe({
      next: () => {
        this.busy.set(false);
        this.changed.emit();
      },
      error: (e: HttpErrorResponse) => {
        this.busy.set(false);
        this.error.set(httpErrorText(e, 'Das konnte nicht gespeichert werden.'));
      },
    });
  }
}
