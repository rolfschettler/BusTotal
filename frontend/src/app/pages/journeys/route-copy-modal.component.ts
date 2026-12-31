import { HttpErrorResponse } from '@angular/common/http';
import { Component, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { httpErrorText } from '../../core/http-error';
import { JourneyDetail, JourneyDetailSection, JourneyService } from '../../core/journey.service';

const MAX_BUSES = 20;

/** Ist die Strecke dieses Busses geplant (mit Route oder eigenen Kilometern)? */
export const isPlanned = (s: JourneyDetailSection) => !!s.trip || !!s.own;

/**
 * Fenster „Strecke kopieren“: Die geplante Strecke eines Busses gilt danach auch für die gewählten Busse, auf Wunsch kommt ein Bus dazu.
 * Der Kartendienst wird nicht noch einmal gefragt. Schließt mit der geänderten Reise.
 */
@Component({
  selector: 'app-route-copy-modal',
  imports: [FormsModule],
  template: `
    <form (ngSubmit)="submit()" novalidate>
      <div class="modal-header">
        <h2 class="modal-title fs-5">Strecke auf weiteren Bus kopieren</h2>
        <button type="button" class="btn-close" aria-label="Schließen" (click)="modal.dismiss()"></button>
      </div>
      <div class="modal-body">
        @if (planned().length > 1) {
          <label class="form-label" for="copyFrom">Strecke von</label>
          <select id="copyFrom" name="from" class="form-select mb-3" [ngModel]="from()" (ngModelChange)="choose($event)">
            @for (s of planned(); track s.id) { <option [value]="s.id">Bus {{ s.bus_no }}: {{ s.title }}</option> }
          </select>
        } @else {
          <p>Kopiert wird die Strecke von <strong>Bus {{ source()?.bus_no }}</strong>: {{ source()?.title }}</p>
        }
        @if (others().length) {
          <div class="form-label" id="copyTo">Kopieren auf</div>
          <div role="group" aria-labelledby="copyTo" class="mb-3">
            @for (s of others(); track s.id) {
              <div class="form-check">
                <input class="form-check-input" type="checkbox" [id]="'copy_' + s.bus_no" [name]="'bus' + s.bus_no" [ngModel]="chosen().has(s.id)" (ngModelChange)="toggle(s.id, $event)" />
                <label class="form-check-label" [for]="'copy_' + s.bus_no">{{ label(s) }}</label>
              </div>
            }
          </div>
        }
        <label class="form-label" for="copyExtra">Zusätzliche Busse</label>
        <input id="copyExtra" name="extra" type="number" min="0" step="1" class="form-control" style="max-width: 8rem" [ngModel]="extra()" (ngModelChange)="extra.set($event); error.set(null)" />
        <div class="form-text">Fahren mehr Busse mit als bisher? Sie bekommen denselben Fahrzeugtyp wie Bus {{ source()?.bus_no }}.</div>
        <p class="small mt-3 mb-0">Danach hat jeder Bus seine eigene Strecke. Ändern Sie eine, bleiben die anderen, wie sie sind.</p>
        @if (error(); as e) { <div class="alert alert-danger py-2 small mt-3 mb-0" role="alert">{{ e }}</div> }
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-outline-secondary" (click)="modal.dismiss()">Abbrechen</button>
        <button type="submit" class="btn btn-primary" ngbAutofocus [disabled]="saving()">
          @if (saving()) { <span class="spinner-border spinner-border-sm me-1" aria-hidden="true"></span> }
          Kopieren
        </button>
      </div>
    </form>
  `,
})
export class RouteCopyModalComponent {
  modal = inject(NgbActiveModal);
  private api = inject(JourneyService);

  private journey = signal<JourneyDetail | null>(null);
  from = signal('');
  chosen = signal<ReadonlySet<string>>(new Set());
  extra = signal<number | null>(0);
  error = signal<string | null>(null);
  saving = signal(false);

  planned = computed(() => (this.journey()?.sections ?? []).filter((s) => s.by_route !== false && isPlanned(s) && !s.ride?.included));
  source = computed(() => this.planned().find((s) => s.id === this.from()));
  others = computed(() => (this.journey()?.sections ?? []).filter((s) => s.id !== this.from() && (!s.ride || s.ride.id === this.source()?.ride?.id)));

  /** Öffnet das Fenster; liefert die geänderte Reise, null bei Abbruch. */
  static ask(modals: NgbModal, journey: JourneyDetail): Promise<JourneyDetail | null> {
    const ref = modals.open(RouteCopyModalComponent, { centered: true });
    (ref.componentInstance as RouteCopyModalComponent).show(journey);
    return ref.result.then((j: JourneyDetail) => j, () => null);
  }

  show(journey: JourneyDetail) {
    this.journey.set(journey);
    this.choose(this.planned()[0]?.id ?? '');
    // Hat schon jeder Bus eine Strecke, geht es meist um einen weiteren
    if (!this.others().some((s) => !isPlanned(s))) this.extra.set(1);
  }

  /** Vorgewählt sind die Busse ohne Strecke */
  choose(id: string) {
    this.from.set(id);
    this.chosen.set(new Set(this.others().filter((s) => !isPlanned(s)).map((s) => s.id)));
  }

  toggle(id: string, on: boolean) {
    this.error.set(null);
    this.chosen.update((c) => new Set(on ? [...c, id] : [...c].filter((x) => x !== id)));
  }

  /** „Bus 2 (Reisebus): noch ohne Strecke“ */
  label(s: JourneyDetailSection): string {
    const type = s.vehicles[0]?.label;
    return `Bus ${s.bus_no}${type ? ` (${type})` : ''}: ${isPlanned(s) ? 'Die vorhandene Strecke wird ersetzt' : 'noch ohne Strecke'}`;
  }

  submit() {
    if (this.saving()) return;
    const extra = Number(this.extra() ?? 0);
    const free = MAX_BUSES - (this.journey()?.sections.length ?? 0);
    if (!Number.isInteger(extra) || extra < 0 || extra > free) return this.error.set(`Bitte 0 bis ${free} zusätzliche Busse angeben. Eine Fahrt hat höchstens ${MAX_BUSES}.`);
    if (!this.chosen().size && !extra) return this.error.set('Bitte einen Bus ankreuzen oder zusätzliche Busse angeben.');
    this.error.set(null);
    this.saving.set(true);
    this.api.copySection(this.journey()!.id, this.from(), [...this.chosen()], extra).subscribe({
      next: (j) => this.modal.close(j),
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.error.set(httpErrorText(e, 'Die Strecke konnte nicht kopiert werden.'));
      },
    });
  }
}
