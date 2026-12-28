import { Component, EventEmitter, Input, Output } from '@angular/core';
import { RouterLink } from '@angular/router';
import { TripOrder } from '../../core/trip-order.service';
import { LineStep, RouteLineComponent } from '../../shared/route-line.component';
import { NextAction, TRIP_ORDER_STEPS, nextStepText } from './trip-order-steps';

/**
 * Ablaufleiste oben im Fahrtauftrag: wo er steht, was als Nächstes zu tun ist und die eine Taste dafür (`action`). Weitere Tasten des
 * Ablaufs stehen im Inhalt des Bausteins, ungefüllt direkt daneben: Jede behält so ihren Platz, egal wie weit der Auftrag ist.
 */
@Component({
  selector: 'app-trip-order-steps',
  imports: [RouteLineComponent, RouterLink],
  template: `
    <app-route-line [steps]="line">
      <div>
        @if (order.cancelled_at) { <span class="flag flag-danger me-2">Abgesagt</span> }
        <strong>Nächster Schritt:</strong> {{ action?.text ?? text }}
      </div>
      <div class="d-flex flex-wrap align-items-center gap-2 mt-3">
      @if (action; as a) {
        <button type="button" class="btn btn-primary" [disabled]="busy" [attr.title]="a.hint ?? null" (click)="act.emit(a.kind)">
          @if (busy) { <span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span> }
          @else { <i class="bi me-1" [class]="a.icon" aria-hidden="true"></i> }
          {{ a.label }}
        </button>
      }
      <ng-content />
      @if (action; as a) {
        @if (a.later) {
          <!-- Angabe, keine Taste: farbig, weil sie sagt, wie es weitergeht. Dieselbe Farbe wie Offenes in den Listen. -->
          <span class="d-inline-flex align-items-center ms-3 fw-bold text-warning-emphasis"><i class="bi bi-clipboard-check me-2" aria-hidden="true"></i>{{ a.later }}</span>
        }
        @if (a.board; as b) {
          <a class="btn btn-outline-secondary" routerLink="/plantafel" [queryParams]="b" title="Öffnet die Plantafel beim Tag dieser Fahrt. Dort sehen Sie, wer frei ist, und ziehen die Fahrt auf Bus oder Fahrer.">
            <i class="bi bi-calendar3-range me-1" aria-hidden="true"></i>Auf der Plantafel disponieren
          </a>
        }
      }
      </div>
    </app-route-line>
  `,
})
export class TripOrderStepsComponent {
  @Input({ required: true }) order!: Pick<TripOrder, 'status' | 'number' | 'cancelled_at'>;
  @Input() missing: string[] | null = null;
  @Input() action: NextAction | null = null;
  @Input() busy = false;
  @Output() act = new EventEmitter<NextAction['kind']>();
  /** Erledigt sind alle Haltestellen vor der aktuellen; abgesagt: keine aktuelle. */
  get line(): LineStep[] {
    const current = TRIP_ORDER_STEPS.findIndex((s) => s.value === this.order.status);
    return TRIP_ORDER_STEPS.map((s, i) => ({
      label: s.label,
      state: this.order.cancelled_at ? 'open' : i < current || this.order.status === 'erledigt' ? 'done' : i === current ? 'current' : 'open',
    }));
  }

  get text(): string {
    return nextStepText(this.order, this.missing);
  }
}
