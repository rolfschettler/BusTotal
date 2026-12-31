import { HttpErrorResponse } from '@angular/common/http';
import { Component, ElementRef, OnInit, computed, inject, signal } from '@angular/core';
import { FormBuilder, FormsModule, NgForm, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { EmptyDateDirective } from '../../shared/empty-date.directive';
import { BackNavigation } from '../../core/back-navigation.service';
import { AuthService } from '../../core/auth.service';
import { ConfirmService } from '../../core/confirm.service';
import { ListMemory } from '../../core/list-memory.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { HelpLinkComponent } from '../../help/help-link.component';
import { HelpService } from '../../help/help.service';
import { Option, Vehicle, VehicleBlock, VehicleInput, VehicleOptions, VehicleService } from '../../core/vehicle.service';
import { daysUntil, deadlineState, deadlineText, germanDate } from '../../shared/deadline';

type Tab = 'stamm' | 'sperren';

/**
 * Fahrzeugformular nach dem Formular-Muster (docs/ClaudeCodePatterns/EditFormPattern.md), Vorbild: Kundenformular.
 * Reiter „Werkstatt und Sperren“: Zeiträume, in denen der Bus nicht fahren kann (wie die Abwesenheiten beim Fahrer).
 * Die Buchhaltung darf lesen, aber nicht ändern: Für sie ist das Formular gesperrt.
 */
@Component({
  selector: 'app-vehicle-form',
  imports: [FormErrorsDirective, ReactiveFormsModule, FormsModule, HelpLinkComponent, EmptyDateDirective],
  templateUrl: './vehicle-form.component.html',
  host: { class: 'form-page form-page-record' },
})
export class VehicleFormComponent implements OnInit {
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private api = inject(VehicleService);
  private fb = inject(FormBuilder);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private backNav = inject(BackNavigation);
  private auth = inject(AuthService);
  private confirm = inject(ConfirmService);
  private memory = inject(ListMemory);
  private help = inject(HelpService);

  isAdmin = computed(() => this.auth.user()?.role === 'admin');
  canEdit = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  id: string | null = null;
  vehicle = signal<Vehicle | null>(null);
  options = signal<VehicleOptions | null>(null);
  message = signal<{ ok: boolean; text: string } | null>(null);
  fieldErrors = signal<Record<string, string>>({});
  saving = signal(false);
  loading = signal(false);
  /** Nach dem ersten Speichern-Versuch markiert das Formular fehlerhafte Felder. */
  formSubmitted = signal(false);
  tab = signal<Tab>('stamm');
  blockEdit = signal<VehicleBlock | null>(null);
  blockSubmitted = signal(false);
  /** Stand beim Öffnen der Sperre: Daran ist zu erkennen, ob etwas geändert wurde. */
  private blockBefore = '';
  readonly date = germanDate;
  archived = computed(() => !!this.vehicle()?.deleted_at);
  /** Gesperrt: archiviert oder keine Berechtigung zum Ändern. */
  readOnly = computed(() => this.archived() || !this.canEdit());

  /** Die vier Fristfelder, in der Reihenfolge der Oberfläche. Kurze Labels (einzeilig), die ganze Bezeichnung steht im Hinweis. */
  readonly deadlineFields = [
    { field: 'hu_due_date', label: 'HU fällig', hint: 'Hauptuntersuchung', help: 'fristen' },
    { field: 'sp_due_date', label: 'SP fällig', hint: 'Sicherheitsprüfung', help: 'fristen' },
    { field: 'tachograph_due_date', label: 'Tacho fällig', hint: 'Fahrtenschreiber', help: 'fristen' },
    { field: 'tachograph_read_due_date', label: 'Auslesen bis', hint: 'Fahrzeugeinheit, alle 90 Tage', warn: 14, help: 'tacho-auslesen' },
    { field: 'service_due_date', label: 'Wartung fällig', hint: 'nächste Inspektion', help: 'fristen' },
  ] as const;

  form = this.fb.nonNullable.group({
    fleet_number: ['', [Validators.required, Validators.maxLength(30)]],
    license_plate: ['', [Validators.required, Validators.maxLength(20)]],
    type: ['reisebus', Validators.required],
    manufacturer: [''],
    model: [''],
    year_built: [null as number | null, [Validators.min(1950), Validators.max(new Date().getFullYear() + 1)]],
    vin: ['', Validators.pattern(/^[A-HJ-NPR-Za-hj-npr-z0-9]{17}$/)],
    seats: [null as number | null, [Validators.required, Validators.min(1), Validators.max(200)]],
    cost_per_km: [null as number | null, [Validators.min(0), Validators.max(999)]],
    equipment: [[] as string[]],
    length_m: [null as number | null, [Validators.min(1), Validators.max(30)]],
    width_m: [null as number | null, [Validators.min(1), Validators.max(5)]],
    height_m: [null as number | null, [Validators.min(1), Validators.max(6)]],
    gross_weight_kg: [null as number | null, [Validators.min(500), Validators.max(60000)]],
    hu_due_date: [''],
    sp_due_date: [''],
    tachograph_due_date: [''],
    tachograph_read_due_date: [''],
    service_due_date: [''],
    notes: [''],
  });

  ngOnInit() {
    this.api.options().subscribe((o) => this.options.set(o));
    this.id = this.route.snapshot.paramMap.get('id');
    if (this.id) {
      if (this.route.snapshot.fragment === 'sperren') void this.show('sperren'); // von der Plantafel
      this.memory.follow('fahrzeuge', this.id); // der Rücksprung zur Liste landet auf diesem Fahrzeug
      this.load(this.id);
    }
    else if (!this.canEdit()) this.router.navigate(['/fahrzeuge']);
  }

  invalid(name: keyof typeof this.form.controls): boolean {
    return (this.formSubmitted() && this.form.controls[name].invalid) || !!this.fieldErrors()[name];
  }

  private load(id: string) {
    this.loading.set(true);
    this.api.get(id).subscribe({
      next: (v) => {
        this.loading.set(false);
        this.vehicle.set(v);
        this.form.patchValue(this.toFormValue(v), { emitEvent: false });
        if (this.readOnly()) this.form.disable({ emitEvent: false });
      },
      error: () => {
        this.loading.set(false);
        this.router.navigate(['/fahrzeuge']);
      },
    });
  }

  private toFormValue(v: Vehicle) {
    const value = { ...v, equipment: v.equipment ?? [] } as Record<string, unknown>;
    for (const k of Object.keys(value)) if (value[k] === null && typeof this.form.controls[k as keyof typeof this.form.controls]?.value === 'string') value[k] = '';
    return value as never;
  }

  // ---------- Werkstatt und Sperren ----------

  /** Wechselt den Reiter. Angefangene Eingaben gehen nie still verloren. */
  async show(tab: Tab) {
    if (tab === this.tab()) return;
    if (this.form.dirty || this.blockChanged()) {
      const ok = await this.confirm.ask({ title: 'Änderungen verwerfen?', message: 'Auf diesem Reiter gibt es ungespeicherte Änderungen.', confirmLabel: 'Verwerfen', cancelLabel: 'Weiter bearbeiten', danger: true });
      if (!ok) return;
      this.cancel();
    }
    this.blockEdit.set(null);
    this.message.set(null);
    this.fieldErrors.set({});
    this.tab.set(tab);
    this.help.setAnchor(tab === 'sperren' ? 'sperren' : null);
  }

  private blockChanged(): boolean {
    const b = this.blockEdit();
    return !!b && JSON.stringify(b) !== this.blockBefore;
  }

  newBlock() {
    this.editBlock({ type: 'werkstatt', start_date: '', end_date: '', notes: null });
  }

  editBlock(b: VehicleBlock) {
    this.blockSubmitted.set(false);
    this.fieldErrors.set({});
    this.message.set(null);
    this.blockBefore = JSON.stringify(b);
    this.blockEdit.set({ ...b });
  }

  endBeforeStart(b: VehicleBlock): boolean {
    return !!b.start_date && !!b.end_date && b.end_date < b.start_date;
  }

  saveBlock(f: NgForm) {
    const b = this.blockEdit();
    if (!b || !this.id) return;
    this.blockSubmitted.set(true);
    if (f.invalid || this.endBeforeStart(b)) return;
    this.api.saveBlock(this.id, { ...b, notes: b.notes || null }).subscribe({
      next: () => {
        this.blockEdit.set(null);
        this.fieldErrors.set({});
        this.reloadBlocks('Sperre gespeichert.');
      },
      error: (e: HttpErrorResponse) => {
        this.fieldErrors.set(fieldErrors(e));
        this.notify(false, httpErrorText(e, 'Die Sperre konnte nicht gespeichert werden.'));
      },
    });
  }

  async deleteBlock(b: VehicleBlock) {
    if (!this.id || !b.id) return;
    const ok = await this.confirm.ask({
      title: 'Sperre löschen',
      message: `${this.blockLabel(b.type)} vom ${germanDate(b.start_date)} bis ${germanDate(b.end_date)} wirklich löschen? Der Bus ist dann in dieser Zeit wieder frei.`,
      confirmLabel: 'Löschen', danger: true,
    });
    if (!ok) return;
    this.api.deleteBlock(this.id, b.id).subscribe({
      next: () => this.reloadBlocks('Sperre gelöscht.'),
      error: (e: HttpErrorResponse) => this.notify(false, httpErrorText(e, 'Die Sperre konnte nicht gelöscht werden.')),
    });
  }

  private reloadBlocks(text: string) {
    this.api.get(this.id!).subscribe((v) => {
      this.vehicle.set(v);
      this.notify(true, text);
    });
  }

  blockLabel(value: string): string {
    return this.options()?.block_types?.find((t) => t.value === value)?.label ?? value;
  }

  /** Dauer in Kalendertagen, Beginn und Ende zählen mit. */
  days(b: VehicleBlock): number {
    return Math.round((Date.parse(b.end_date) - Date.parse(b.start_date)) / 86_400_000) + 1;
  }

  // ---------- Ausstattung ----------

  has(key: string): boolean {
    return this.form.controls.equipment.value.includes(key);
  }

  toggle(key: string, on: boolean) {
    const list = this.form.controls.equipment.value.filter((k) => k !== key);
    if (on) list.push(key);
    this.form.controls.equipment.setValue(list);
    this.form.controls.equipment.markAsDirty();
  }

  // ---------- Fristen ----------

  /** "in 12 Tagen" oder "seit 3 Tagen abgelaufen" unter dem Datumsfeld, damit man die Dringlichkeit sofort sieht. */
  deadlineInfo(field: string): { text: string; cls: string } | null {
    const iso = (this.form.getRawValue() as Record<string, unknown>)[field];
    if (typeof iso !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(iso)) return null;
    const days = daysUntil(iso);
    const state = deadlineState(days, (this.deadlineFields.find((d) => d.field === field) as { warn?: number } | undefined)?.warn);
    return { text: deadlineText(days), cls: state === 'overdue' ? 'text-danger' : state === 'soon' ? 'text-warning-emphasis' : 'text-body-secondary' };
  }

  // ---------- Speichern ----------

  save() {
    this.formSubmitted.set(true);
    if (this.form.invalid) {
      this.notify(false, 'Bitte die markierten Felder korrigieren.');
      return;
    }
    // Leere Felder als null senden, nicht als Text "". Ausstattung bleibt eine Liste.
    const raw = this.form.getRawValue() as Record<string, unknown>;
    const body = Object.fromEntries(Object.entries(raw).map(([k, v]) => [k, v === '' ? null : v])) as unknown as VehicleInput;

    this.saving.set(true);
    const req = this.id ? this.api.update(this.id, body) : this.api.create(body);
    req.subscribe({
      next: (v) => {
        this.saving.set(false);
        if (!this.id) {
          this.form.markAsPristine(); // gespeichert: beim Wechsel zum neuen Datensatz nicht nachfragen
          this.router.navigate(['/fahrzeuge', v.id]);
          return;
        }
        this.vehicle.set(v);
        this.form.patchValue(this.toFormValue(v), { emitEvent: false });
        this.form.markAsPristine();
        this.formSubmitted.set(false);
        this.fieldErrors.set({});
        this.notify(true, 'Gespeichert.');
      },
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        const errors: Record<string, string[]> = e.error?.errors ?? {};
        this.fieldErrors.set(Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v[0]])));
        this.notify(false, httpErrorText(e, 'Speichern fehlgeschlagen.'));
      },
    });
  }

  /** „Zurück“ oben. Nach ungespeicherten Änderungen fragt `canLeave`. */
  back() {
    void this.backNav.back('/fahrzeuge');
  }

  canLeave = useFormPage({
    unsaved: () => !this.readOnly() && (this.form.dirty || this.blockChanged()),
    save: () => {
      if (this.tab() === 'sperren') {
        this.host.nativeElement.querySelector<HTMLFormElement>('#blockForm')?.requestSubmit();
        return;
      }
      if (!this.readOnly() && !this.saving() && !this.loading() && (!this.id || this.form.dirty)) this.save();
    },
  });

  /** Eingaben verwerfen, Formular auf den gespeicherten Stand zurücksetzen. */
  cancel() {
    const v = this.vehicle();
    this.form.reset(undefined, { emitEvent: false });
    if (v) this.form.patchValue(this.toFormValue(v), { emitEvent: false });
    this.form.markAsPristine();
    this.formSubmitted.set(false);
    this.fieldErrors.set({});
    this.message.set(null);
  }

  async archive() {
    if (!this.id) return;
    const ok = await this.confirm.ask({
      title: 'Fahrzeug archivieren',
      message: 'Das Fahrzeug verschwindet aus der Liste, bleibt aber für spätere Aufträge und Belege erhalten.',
      confirmLabel: 'Archivieren',
    });
    if (!ok) return;
    this.api.archive(this.id).subscribe(() => {
      this.form.markAsPristine();
      this.router.navigate(['/fahrzeuge']);
    });
  }

  /** Trägt „heute ausgelesen“ ein; der Server setzt die nächste Frist (90 Tage). Nur bei gespeichertem Formular, sonst gingen Eingaben verloren. */
  readingBusy = signal(false);
  markRead() {
    if (!this.id || this.form.dirty) return;
    this.readingBusy.set(true);
    this.api.markTachographRead(this.id).subscribe({
      next: (v) => {
        this.readingBusy.set(false);
        this.vehicle.set(v);
        this.form.patchValue(this.toFormValue(v), { emitEvent: false });
        this.form.markAsPristine();
        this.notify(true, `Fahrzeugeinheit als heute ausgelesen eingetragen. Nächste Frist: ${germanDate(v.tachograph_read_due_date)}.`);
      },
      error: (e) => {
        this.readingBusy.set(false);
        this.notify(false, httpErrorText(e, 'Das Eintragen hat nicht geklappt.'));
      },
    });
  }

  restore() {
    if (!this.id) return;
    this.api.restore(this.id).subscribe((v) => {
      this.vehicle.set(v);
      if (this.canEdit()) this.form.enable({ emitEvent: false });
      this.notify(true, 'Fahrzeug wiederhergestellt.');
    });
  }

  typeLabel(options: Option[], value: string) {
    return options.find((o) => o.value === value)?.label ?? value;
  }

  /** Meldung oben zeigen UND dorthin scrollen (Speichern sitzt weit unten). Gescrollt wird am eigenen Host. */
  private notify(ok: boolean, text: string) {
    this.message.set({ ok, text });
    this.host.nativeElement.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
}
