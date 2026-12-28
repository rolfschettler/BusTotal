import { Component, DestroyRef, ElementRef, Injectable, afterNextRender, computed, inject, signal } from '@angular/core';
import { NgbActiveModal, NgbModal } from '@ng-bootstrap/ng-bootstrap';

export interface DialogText {
  title: string;
  /** Kurze Sätze: was das für die Daten heißt */
  facts: string[];
  warnings?: string[];
}

/** Was nach dem Vorgang gilt. */
export interface DialogOutcome extends DialogText {
  closeLabel?: string;
  /** Folgt auf das Schließen, z. B. der Weg zur Anmeldung. */
  next?: () => void;
}

/** Ein Eingriff in die Datensicherung: vorher, währenddessen, danach. */
export interface DialogTask {
  ask: DialogText & {
    confirmLabel: string;
    /** Muss eingetippt werden. */
    word?: string;
    /** Die Haupttaste wählt eine Datei mit dieser Endung aus, dann erst geht es los. */
    file?: string;
    /** Eigene Dateiauswahl statt der einfachen des Browsers; null: abgebrochen */
    pick?: () => Promise<File | null>;
  };
  /** Was gerade läuft; `progress` nennt den aktuellen Schritt. */
  running: { title: string; hint: string; progress?: () => string | null };
  /** Lässt sich abbrechen, ohne etwas zu beschädigen. */
  cancellable?: boolean;
  run: (signal: AbortSignal, file?: File) => Promise<DialogOutcome>;
  /** Fehler oder Abbruch: sagt, ob etwas geändert wurde und wie es weitergeht. */
  failed: (err: unknown) => DialogText | Promise<DialogText>;
}

type Phase = 'ask' | 'running' | 'ok' | 'failed';

/**
 * Fenster für Sichern, Wiederherstellen und Zurückholen. Der Benutzer sieht darin zu jedem Zeitpunkt, was passieren wird, was
 * gerade läuft (mit Dauer) und was danach gilt. Das Ergebnis bleibt stehen, bis er es schließt. Öffnen: `BackupDialogService`.
 */
@Component({
  selector: 'app-backup-dialog',
  host: { '(window:beforeunload)': 'warnOnClose($event)' },
  template: `
    @switch (phase()) {
      @case ('ask') {
        <form (submit)="$event.preventDefault(); task.ask.file ? choose(picker) : start()">
          <div class="modal-header"><h2 class="modal-title fs-5">{{ task.ask.title }}</h2></div>
          <div class="modal-body">
            @for (w of task.ask.warnings; track $index) { <div class="alert alert-warning py-2">{{ w }}</div> }
            <ul class="ps-3 mb-0">
              @for (f of task.ask.facts; track $index) { <li>{{ f }}</li> }
            </ul>
            @if (task.ask.word; as word) {
              <label class="form-label mt-3" for="backup_word">Zur Bestätigung {{ word }} eintippen <span class="text-danger">*</span></label>
              <input id="backup_word" class="form-control" [class.is-invalid]="mistyped()" autocomplete="off" autocapitalize="characters" [value]="typed()" (input)="typed.set($any($event.target).value)" />
              <div class="invalid-feedback">Das stimmt nicht überein. Bitte {{ word }} eintippen.</div>
            }
            <input #picker type="file" hidden [accept]="task.ask.file ?? ''" (change)="picked(picker)" />
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" (click)="close()">Abbrechen</button>
            <button type="submit" class="btn" [class.btn-danger]="task.ask.word" [class.btn-primary]="!task.ask.word"
                    [disabled]="!confirmed()" [attr.title]="confirmed() ? null : 'Erst ' + task.ask.word + ' eintippen'">{{ task.ask.confirmLabel }}</button>
          </div>
        </form>
      }
      @case ('running') {
        <div class="modal-header"><h2 class="modal-title fs-5">{{ task.running.title }}</h2></div>
        <div class="modal-body">
          <p class="d-flex align-items-center gap-2 mb-2" role="status">
            <span class="spinner-border spinner-border-sm text-primary" aria-hidden="true"></span>
            <b>{{ cancelling() ? 'Wird abgebrochen …' : (task.running.progress?.() ?? 'Läuft …') }}</b>
          </p>
          <p class="mb-0">{{ task.running.hint }} Läuft seit {{ elapsedText() }}.</p>
        </div>
        @if (task.cancellable) {
          <div class="modal-footer">
            <button type="button" class="btn btn-outline-secondary" [disabled]="cancelling()" [attr.title]="cancelling() ? 'Wird abgebrochen' : null" (click)="cancel()">Abbrechen</button>
          </div>
        }
      }
      @default {
        @if (outcome(); as o) {
          <div class="modal-header"><h2 class="modal-title fs-5">{{ o.title }}</h2></div>
          <div class="modal-body">
            @if (phase() === 'ok') {
              <p role="status"><span class="badge text-bg-success">Erfolgreich abgeschlossen</span></p>
            } @else {
              <p role="alert"><span class="badge text-bg-danger">Nicht abgeschlossen</span></p>
            }
            @for (w of o.warnings; track $index) { <div class="alert alert-warning py-2">{{ w }}</div> }
            <ul class="ps-3 mb-0">
              @for (f of o.facts; track $index) { <li>{{ f }}</li> }
            </ul>
          </div>
          <div class="modal-footer">
            <button type="button" class="btn btn-primary" (click)="close()">{{ o.closeLabel ?? 'Schließen' }}</button>
          </div>
        }
      }
    }
  `,
})
export class BackupDialogComponent {
  private modal = inject(NgbActiveModal);

  /** Setzt der Dienst direkt nach dem Öffnen. */
  task!: DialogTask;

  readonly phase = signal<Phase>('ask');
  readonly outcome = signal<DialogOutcome | null>(null);
  readonly typed = signal('');
  readonly cancelling = signal(false);
  private readonly elapsed = signal(0);
  private timer: ReturnType<typeof setInterval> | undefined;
  private controller: AbortController | null = null;

  readonly running = computed(() => this.phase() === 'running');
  readonly elapsedText = computed(() => {
    const s = this.elapsed();
    return s < 60 ? `${s} s` : `${Math.floor(s / 60)} min ${String(s % 60).padStart(2, '0')} s`;
  });

  constructor() {
    const host = inject<ElementRef<HTMLElement>>(ElementRef).nativeElement;
    afterNextRender(() => setTimeout(() => host.querySelector<HTMLInputElement>('input.form-control')?.focus()));
    inject(DestroyRef).onDestroy(() => {
      clearInterval(this.timer);
      this.controller?.abort();
    });
  }

  /** Groß- und Kleinschreibung sind egal. */
  confirmed(): boolean {
    const word = this.task.ask.word;
    return !word || this.typed().trim().toLocaleUpperCase('de-DE') === word;
  }

  /** Schon beim Tippen: passt der Anfang nicht, ist das Feld sofort rot. */
  mistyped(): boolean {
    const word = this.task.ask.word;
    return !!word && !word.startsWith(this.typed().trim().toLocaleUpperCase('de-DE'));
  }

  async choose(picker: HTMLInputElement): Promise<void> {
    if (!this.task.ask.pick) return picker.click();
    try {
      const file = await this.task.ask.pick();
      if (file) await this.start(file);
    } catch (err) {
      this.outcome.set(await this.task.failed(err));
      this.phase.set('failed');
    }
  }

  picked(picker: HTMLInputElement): void {
    const file = picker.files?.[0];
    if (file) void this.start(file);
  }

  async start(file?: File): Promise<void> {
    if (this.phase() !== 'ask' || !this.confirmed()) return;
    const started = Date.now();
    this.elapsed.set(0);
    this.timer = setInterval(() => this.elapsed.set(Math.floor((Date.now() - started) / 1000)), 1000);
    this.controller = new AbortController();
    this.phase.set('running');
    try {
      this.outcome.set(await this.task.run(this.controller.signal, file));
      this.phase.set('ok');
    } catch (err) {
      this.outcome.set(await this.task.failed(err));
      this.phase.set('failed');
    } finally {
      clearInterval(this.timer);
      this.controller = null;
    }
  }

  cancel(): void {
    if (!this.running() || !this.task.cancellable) return;
    this.cancelling.set(true);
    this.controller?.abort();
  }

  /** Schließt das Fenster, aber nie, solange etwas läuft (`beforeDismiss` im Dienst). */
  close(): void {
    this.modal.dismiss();
  }

  warnOnClose(event: BeforeUnloadEvent): void {
    if (this.running()) event.preventDefault();
  }
}

/** Öffnet das Fenster und weiß, ob gerade etwas läuft. */
@Injectable({ providedIn: 'root' })
export class BackupDialogService {
  private modals = inject(NgbModal);
  private readonly current = signal<BackupDialogComponent | null>(null);

  readonly running = computed(() => this.current()?.running() ?? false);

  open(task: DialogTask): void {
    if (this.current()) return;
    const ref = this.modals.open(BackupDialogComponent, {
      centered: true,
      scrollable: true,
      size: 'lg',
      backdrop: 'static', // ein Klick daneben schließt nichts
      beforeDismiss: () => !dialog.running(),
    });
    const dialog = ref.componentInstance as BackupDialogComponent;
    dialog.task = task;
    this.current.set(dialog);
    const closed = () => {
      this.current.set(null);
      dialog.outcome()?.next?.();
    };
    ref.result.then(closed, closed);
  }
}
