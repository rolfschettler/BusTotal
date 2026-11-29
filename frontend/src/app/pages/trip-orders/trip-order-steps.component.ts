import { Component, EventEmitter, Input, Output } from '@angular/core';
import { TripOrder } from '../../core/trip-order.service';
import { LineStep, RouteLineComponent } from '../../shared/route-line.component';
import { NextAction, TRIP_ORDER_STEPS, nextStepText } from './trip-order-steps';

/** Ablaufleiste oben im Fahrtauftrag: wo er steht, was als Nächstes zu tun ist und die eine Taste dafür (`action`). */
@Component({
  selector: 'app-trip-order-steps',
  imports: [RouteLineComponent],
  template: `
    <app-route-line [steps]="line">
      <div>
        @if (order.cancelled_at) { <span class="flag flag-danger me-2">Abgesagt</span> }
        <strong>Nächster Schritt:</strong> {{ action?.text ?? text }}
      </div>
      @if (action; as a) {
        <button type="button" class="btn btn-primary mt-3" [disabled]="busy" (click)="act.emit(a.kind)">
          @if (busy) { <span class="spinner-border spinner-border-sm me-2" aria-hidden="true"></span> }
          @else { <i class="bi me-1" [class]="a.icon" aria-hidden="true"></i> }
          {{ a.label }}
        </button>
      }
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
