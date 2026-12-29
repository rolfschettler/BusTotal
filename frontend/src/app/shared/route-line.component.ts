import { Component, computed, input } from '@angular/core';

export interface LineStep {
  label: string;
  state: 'done' | 'current' | 'open';
  /** Bereich des Ablaufs, z. B. „Vor der Fahrt“: Jeder Bereich bekommt seine Überschrift und eine eigene Fläche. */
  phase?: string;
}

/**
 * Der Linienplan eines Vorgangs: die Haltestellen von links nach rechts, die erledigten verbunden, die aktuelle markiert.
 * Darunter (als Inhalt) der Satz zum nächsten Schritt und daneben seine eine Taste (`.next-step`).
 *
 *   <app-route-line [steps]="line()"> … nächster Schritt … </app-route-line>
 */
@Component({
  selector: 'app-route-line',
  template: `
    <div class="route-phases">
      @for (p of phases(); track p.name) {
        <div [class.route-phase]="p.name" [style.flex-grow]="p.steps.length">
          @if (p.name) { <div class="route-phase-name" aria-hidden="true">{{ p.name }}</div> }
          <ol class="route-line" [attr.aria-label]="p.name ? 'Ablauf, ' + p.name : 'Ablauf'">
            @for (s of p.steps; track s.label) {
              <li [class]="s.state" [attr.aria-current]="s.state === 'current' ? 'step' : null">
                <span class="route-stop" aria-hidden="true"></span>
                <span>{{ s.label }}</span>
                @if (s.state === 'done') { <span class="visually-hidden">(erledigt)</span> }
              </li>
            }
          </ol>
        </div>
      }
    </div>
    <ng-content />
  `,
  host: { class: 'route-panel' },
})
export class RouteLineComponent {
  steps = input.required<readonly LineStep[]>();

  /** Aufeinanderfolgende Haltestellen desselben Bereichs gehören zusammen; ohne Bereiche ist es eine Gruppe. */
  phases = computed(() => {
    const groups: { name: string; steps: LineStep[] }[] = [];
    for (const s of this.steps()) {
      const name = s.phase ?? '';
      const last = groups.at(-1);
      if (last?.name === name) last.steps.push(s);
      else groups.push({ name, steps: [s] });
    }
    return groups;
  });
}
