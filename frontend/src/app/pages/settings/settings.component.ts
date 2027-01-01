import { HttpErrorResponse } from '@angular/common/http';
import { Component, ElementRef, OnInit, computed, inject, signal, viewChild } from '@angular/core';
import { AbstractControl, FormBuilder, FormControl, FormGroup, FormsModule, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { BrandService, textOn } from '../../core/brand.service';
import { Depot, DepotService } from '../../core/depot.service';
import { GeoMatch } from '../../core/route.service';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { PickedPlace, PlaceChoices, PlaceHitsComponent } from '../../shared/place-hits.component';
import { GERMAN_STATES } from '../../core/german-states';
import { ConfirmService } from '../../core/confirm.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { HelpLinkComponent } from '../../help/help-link.component';
import { HelpService } from '../../help/help.service';
import { PricingService, PricingSettings, VehicleRateField } from '../../core/pricing.service';
import { MailSettingsComponent } from './mail-settings.component';
import { ThisPcComponent } from './this-pc.component';
import { NumberRange, ServiceState, SettingsService, TaxRate } from '../../core/settings.service';

type Tab = 'firma' | 'steuern' | 'nummern' | 'preise' | 'betriebshoefe' | 'dienste' | 'email' | 'pc';

/** Eine Zeile der Betriebshof-Tabelle: die Eingaben, dazu der zuletzt gespeicherte Stand und der gefundene Ort. */
interface DepotRow extends Depot {
  /** gespeicherter Stand: ohne Änderung gibt es nichts zu speichern */
  savedName: string;
  savedAddress: string;
  busy: boolean;
  error: string | null;
  /** Treffer zur Wahl, wenn zur Adresse mehrere Orte passen */
  choices: PlaceChoices | null;
}

const toRow = (d: Depot): DepotRow => ({ ...d, savedName: d.name, savedAddress: d.address, busy: false, error: null, choices: null });

/** Lehnt der Server eine Adresse als mehrdeutig ab, nennt er die Treffer zur Wahl. */
function placeChoices(e: HttpErrorResponse, query: string): PlaceChoices | null {
  const match: GeoMatch | undefined = e.error?.reason === 'ambiguous_place' ? e.error.place_match : undefined;
  return match ? { query, hits: match.options, focus: true } : null;
}

/** Der gewählte Treffer für die Anfrage an den Server */
const choiceOf = (p?: PickedPlace) => (p ? { place_choice: { query: p.query, lat: p.hit.lat, lon: p.hit.lon } } : {});

const LOGO_TYPES = ['image/png', 'image/jpeg', 'image/webp'];
const LOGO_MAX_BYTES = 1024 * 1024;

@Component({
  selector: 'app-settings',
  imports: [FormErrorsDirective, ReactiveFormsModule, FormsModule, HelpLinkComponent, PlaceHitsComponent, MailSettingsComponent, ThisPcComponent],
  templateUrl: './settings.component.html',
  styleUrl: './settings.component.scss',
})
export class SettingsComponent implements OnInit {
  private api = inject(SettingsService);
  private pricingApi = inject(PricingService);
  private depotApi = inject(DepotService);
  private fb = inject(FormBuilder);
  private auth = inject(AuthService);
  brand = inject(BrandService);
  private help = inject(HelpService);
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  private confirm = inject(ConfirmService);

  canEdit = computed(() => this.auth.user()?.role === 'admin');
  tab = signal<Tab>('firma');
  /** Der Reiter „E-Mail“ bleibt nach dem ersten Öffnen bestehen, damit beim Wechseln keine Eingabe verloren geht */
  mailOpened = signal(false);
  private mail = viewChild(MailSettingsComponent);
  message = signal<{ ok: boolean; text: string } | null>(null);
  fieldErrors = signal<Record<string, string>>({});
  saving = signal(false);
  /** Nach dem ersten Speichern-Versuch markiert das Formular fehlerhafte Felder (Formular-Muster). */
  formSubmitted = signal(false);
  /** Zuletzt gespeicherter Stand, auf den "Abbrechen" zurücksetzt. */
  private saved: unknown = null;

  company = this.fb.group({
    name: ['', Validators.required],
    legal_form: [''],
    street: [''],
    postal_code: [''],
    city: [''],
    country: ['DE', [Validators.required, Validators.minLength(2), Validators.maxLength(2)]],
    state: [''],
    phone: [''],
    email: ['', Validators.email],
    website: [''],
    tax_number: [''],
    vat_id: [''],
    commercial_register: [''],
    managing_director: [''],
    bank_name: [''],
    iban: [''],
    bic: [''],
    letterhead_note: [''],
    footer_text: [''],
    payment_term_days: [14, [Validators.required, Validators.min(0)]],
    brand_color: ['#1d4e89', Validators.pattern(/^#[0-9a-fA-F]{6}$/)],
  });

  readonly textOn = textOn;

  /** Preisparameter der Preisfindung (Reiter "Preise"). 0 schaltet einen Bestandteil aus. */
  pricing = this.fb.nonNullable.group({
    price_per_km: [0, [Validators.required, Validators.min(0)]],
    empty_km_percent: [100, [Validators.required, Validators.min(0), Validators.max(100)]],
    hourly_rate: [0, [Validators.required, Validators.min(0)]],
    day_rate: [0, [Validators.required, Validators.min(0)]],
    overnight_rate: [0, [Validators.required, Validators.min(0)]],
    minimum_price: [0, [Validators.required, Validators.min(0)]],
    tax_rate: [19, [Validators.required, Validators.min(0), Validators.max(100)]],
    tax_rate_line: [7, [Validators.required, Validators.min(0), Validators.max(100)]],
    tax_rate_school: [7, [Validators.required, Validators.min(0), Validators.max(100)]],
    surcharge_saturday_percent: [0, [Validators.required, Validators.min(0), Validators.max(300)]],
    surcharge_sunday_percent: [0, [Validators.required, Validators.min(0), Validators.max(300)]],
    surcharge_holiday_percent: [0, [Validators.required, Validators.min(0), Validators.max(300)]],
    // Preise je Fahrzeugtyp: je Typ eine Gruppe, entsteht beim Laden aus der Typenliste des Servers. Leer = Standardpreis.
    vehicle_rates: this.fb.group<Record<string, FormGroup>>({}),
  });
  vehicleTypes = signal<{ value: string; label: string }[]>([]);
  /** Bundesländer für die Auswahl in den Firmendaten */
  readonly states = signal(GERMAN_STATES);
  readonly rateFields: { key: VehicleRateField; label: string; step: string }[] = [
    { key: 'price_per_km', label: 'Preis je km (€)', step: '0.01' },
    { key: 'hourly_rate', label: 'Stundensatz (€)', step: '0.01' },
    { key: 'day_rate', label: 'Tagespauschale (€)', step: '0.01' },
    { key: 'overnight_rate', label: 'Übernachtung (€)', step: '0.01' },
    { key: 'minimum_price', label: 'Mindestpreis (€)', step: '0.01' },
  ];
  pricingSubmitted = signal(false);
  private pricingSaved: unknown = null;

  depots = signal<DepotRow[]>([]);
  newDepot = { name: '', address: '' };
  newDepotError = signal<string | null>(null);
  newDepotBusy = signal(false);
  newDepotChoices = signal<PlaceChoices | null>(null);

  /** Dienste: Stand des Routing- und Adressdienstes, das Eingabefeld für den neuen Schlüssel und das Ergebnis von „Verbindung prüfen“ */
  readonly ORS = 'openrouteservice';
  routing = signal<ServiceState | null>(null);
  serviceKey = '';
  serviceBusy = signal(false);
  serviceTest = signal<{ ok: boolean; text: string } | null>(null);

  taxRates = signal<TaxRate[]>([]);
  newTax = { name: '', rate: 0 };
  ranges = signal<NumberRange[]>([]);

  ngOnInit() {
    // Aus dem Versandfenster: „E-Mail einrichten“
    if (this.route.snapshot.queryParamMap.get('reiter') === 'email' && this.canEdit()) this.show('email');
    // Eine Server-Fehlermeldung gilt nur für den abgelehnten Wert: wird das Feld geändert, verschwindet sie.
    for (const [name, control] of Object.entries<AbstractControl>(this.company.controls)) {
      control.valueChanges.subscribe(() => {
        if (this.fieldErrors()[name]) {
          const { [name]: _gone, ...rest } = this.fieldErrors();
          this.fieldErrors.set(rest);
          // Die Fehlermeldung oben gehörte zu diesem Feld: mit der Korrektur verschwindet auch sie.
          if (Object.keys(rest).length === 0 && this.message()?.ok === false) this.message.set(null);
        }
      });
    }
    this.api.getCompany().subscribe((c) => {
      this.company.patchValue(c);
      this.saved = this.company.getRawValue();
      this.company.markAsPristine();
      if (!this.canEdit()) this.company.disable();
    });
    this.loadTaxRates();
    this.loadRanges();
    this.loadDepots();
    if (this.canEdit()) this.loadServices();
    this.pricingApi.get().subscribe({
      next: (p) => {
        this.applyPricing(p);
        if (!this.canEdit()) this.pricing.disable();
      },
      // Ohne geladene Preise darf der Reiter nicht still leer bleiben: sonst sieht es aus, als gäbe es keine Preise.
      error: (e) => this.notify(false, httpErrorText(e, 'Die Preise konnten nicht geladen werden.')),
    });
  }

  /** Server-Stand ins Formular übernehmen (beim Laden und nach dem Speichern) und als Stand für "Abbrechen" merken. */
  private applyPricing(p: PricingSettings) {
    this.vehicleTypes.set(p.vehicle_types);
    const rates = this.pricing.controls.vehicle_rates;
    for (const t of p.vehicle_types) {
      if (!rates.contains(t.value)) {
        rates.addControl(t.value, this.fb.group(Object.fromEntries(this.rateFields.map((f) => [f.key, new FormControl<number | null>(null, Validators.min(0))]))));
      }
    }
    const own = Object.fromEntries(
      p.vehicle_types.map((t) => [t.value, Object.fromEntries(this.rateFields.map((f) => [f.key, p.vehicle_rates[t.value]?.[f.key] == null ? null : Number(p.vehicle_rates[t.value][f.key])]))]),
    );
    this.pricing.reset({ ...this.pricingToForm(p), vehicle_rates: own } as never);
    this.pricingSaved = this.pricing.getRawValue();
  }

  private pricingToForm(p: PricingSettings) {
    return Object.fromEntries(
      Object.entries(p as unknown as Record<string, string | number>)
        .filter(([k]) => k in this.pricing.controls && k !== 'vehicle_rates')
        .map(([k, v]) => [k, Number(v)]),
    );
  }

  /** Platzhalter eines Typ-Feldes: der Standardpreis, der gilt, solange das Feld leer ist. */
  standardOf(key: VehicleRateField): string {
    const v = this.pricing.controls[key].value;
    return `Standard: ${v}`;
  }

  /** Hat der Typ mindestens einen eigenen Preis? (für die Kennzeichnung der Überschrift) */
  hasOwnRates(type: string): boolean {
    return Object.values(this.pricing.controls.vehicle_rates.get(type)?.getRawValue() ?? {}).some((v) => v !== null && v !== '');
  }

  invalidTypeRate(type: string, key: VehicleRateField): boolean {
    return (this.pricingSubmitted() && !!this.pricing.controls.vehicle_rates.get([type, key])?.invalid) || !!this.fieldErrors()[`vehicle_rates.${type}.${key}`];
  }

  /** Ist im aktuellen Reiter etwas ungespeichert? (Nur Firmendaten und Preise sind Formulare.) */
  get dirty(): boolean {
    if (this.tab() === 'dienste') return this.serviceKey.trim() !== '';
    if (this.tab() === 'email') return !!this.mail()?.form.dirty;
    return this.tab() === 'preise' ? this.pricing.dirty : this.company.dirty;
  }

  invalidPricing(name: keyof typeof this.pricing.controls): boolean {
    return (this.pricingSubmitted() && this.pricing.controls[name].invalid) || !!this.fieldErrors()[name];
  }

  savePricing() {
    this.pricingSubmitted.set(true);
    if (this.pricing.invalid) {
      this.notify(false, 'Bitte die markierten Felder korrigieren.');
      return;
    }
    this.saving.set(true);
    this.pricingApi.save(this.pricing.getRawValue()).subscribe({
      next: (p) => {
        this.saving.set(false);
        this.applyPricing(p);
        this.pricingSubmitted.set(false);
        this.ok('Preise gespeichert.');
      },
      error: (e) => {
        this.saving.set(false);
        this.fail(e);
      },
    });
  }

  cancelPricing() {
    this.pricing.reset(this.pricingSaved as never);
    this.pricingSubmitted.set(false);
    this.fieldErrors.set({});
    this.message.set(null);
  }

  private loadTaxRates() {
    this.api.getTaxRates().subscribe((t) => this.taxRates.set(t));
  }
  private loadRanges() {
    this.api.getNumberRanges().subscribe((r) => this.ranges.set(r));
  }
  private loadServices() {
    this.api.getServices().subscribe({
      next: (r) => this.routing.set(r.data.find((x) => x.service === this.ORS) ?? null),
      error: (e) => this.notify(false, httpErrorText(e, 'Die Dienste konnten nicht geladen werden.')),
    });
  }

  /** Eigenen Schlüssel speichern; danach das Feld leeren (der Schlüssel wird nie wieder angezeigt). */
  saveServiceKey() {
    const key = this.serviceKey.trim();
    if (!key) return;
    this.serviceBusy.set(true);
    this.serviceTest.set(null);
    this.api.saveServiceKey(this.ORS, key).subscribe({
      next: (s) => {
        this.serviceBusy.set(false);
        this.routing.set(s);
        this.serviceKey = '';
        this.notify(true, 'Schlüssel gespeichert. Mit „Verbindung prüfen“ können Sie ihn testen.');
      },
      error: (e) => {
        this.serviceBusy.set(false);
        this.fieldErrors.set(fieldErrors(e));
        this.notify(false, httpErrorText(e, 'Der Schlüssel konnte nicht gespeichert werden.'));
      },
    });
  }

  async removeServiceKey() {
    const shared = this.routing()?.shared_available;
    const ok = await this.confirm.ask({
      title: 'Eigenen Schlüssel entfernen',
      message: shared
        ? 'Danach gilt wieder der allgemeine Schlüssel des Servers, den sich mehrere Firmen teilen. Fortfahren?'
        : 'Danach gibt es keinen Schlüssel mehr, und die Streckenplanung ist nicht verfügbar, bis ein neuer eingetragen wird. Fortfahren?',
      confirmLabel: 'Entfernen',
      danger: true,
    });
    if (!ok) return;
    this.serviceBusy.set(true);
    this.serviceTest.set(null);
    this.api.removeServiceKey(this.ORS).subscribe({
      next: (s) => {
        this.serviceBusy.set(false);
        this.routing.set(s);
        this.notify(true, 'Eigener Schlüssel entfernt.');
      },
      error: (e) => {
        this.serviceBusy.set(false);
        this.notify(false, httpErrorText(e, 'Der Schlüssel konnte nicht entfernt werden.'));
      },
    });
  }

  /** „Verbindung prüfen“: eine kleine Anfrage mit dem Schlüssel, der gerade gilt (kostet eine Anfrage beim Dienst). */
  testRouting() {
    this.serviceBusy.set(true);
    this.serviceTest.set(null);
    this.api.testService(this.ORS).subscribe({
      next: (r) => {
        this.serviceBusy.set(false);
        this.serviceTest.set({ ok: r.ok, text: r.message });
      },
      error: (e) => {
        this.serviceBusy.set(false);
        this.serviceTest.set({ ok: false, text: httpErrorText(e, 'Die Verbindung konnte nicht geprüft werden.') });
      },
    });
  }

  cancelService() {
    this.serviceKey = '';
    this.serviceTest.set(null);
    this.message.set(null);
  }

  private loadDepots() {
    this.depotApi.list().subscribe({
      next: (list) => this.depots.set(list.map(toRow)),
      error: (e) => this.notify(false, httpErrorText(e, 'Die Betriebshöfe konnten nicht geladen werden.')),
    });
  }

  show(tab: Tab) {
    this.tab.set(tab);
    if (tab === 'email') this.mailOpened.set(true);
    // Das Hilfefenster folgt dem Reiter.
    this.help.setAnchor({ firma: 'firmendaten', steuern: 'steuersaetze', nummern: 'nummernkreise', preise: 'preise', betriebshoefe: 'betriebshoefe', dienste: 'dienste', email: 'e-mail', pc: 'dieser-pc' }[tab]);
    this.message.set(null);
    this.fieldErrors.set({});
  }

  /** Strg+S speichert den sichtbaren Reiter; beim Verlassen zählt jeder Reiter mit offenen Eingaben. */
  canLeave = useFormPage({
    unsaved: () => this.canEdit() && (this.company.dirty || this.pricing.dirty || this.serviceKey.trim() !== '' || !!this.mail()?.form.dirty),
    save: () => {
      if (!this.canEdit() || this.saving() || this.serviceBusy()) return;
      if (this.tab() === 'firma' && this.company.dirty) this.saveCompany();
      else if (this.tab() === 'preise' && this.pricing.dirty) this.savePricing();
      else if (this.tab() === 'dienste') this.saveServiceKey();
      else if (this.tab() === 'email' && this.mail()?.form.dirty) this.mail()!.save();
    },
  });

  /** Feld rot markieren: Eingabe ungültig (nach Speichern-Versuch) oder vom Server abgelehnt. */
  invalid(name: keyof typeof this.company.controls): boolean {
    return (this.formSubmitted() && this.company.controls[name].invalid) || !!this.fieldErrors()[name];
  }

  /** Tastenleiste "Abbrechen": Eingaben verwerfen, auf den gespeicherten Stand zurücksetzen. */
  cancel() {
    this.company.reset(this.saved as never);
    this.company.markAsPristine();
    this.formSubmitted.set(false);
    this.fieldErrors.set({});
    this.message.set(null);
  }

  saveCompany() {
    this.formSubmitted.set(true);
    if (this.company.invalid) {
      this.notify(false, 'Bitte die markierten Felder korrigieren.');
      return;
    }
    // Leere Felder als null senden, damit der Server sie nicht als Text "" speichert.
    const raw = this.company.getRawValue() as Record<string, unknown>;
    const body = Object.fromEntries(Object.entries(raw).map(([k, v]) => [k, v === '' ? null : v]));
    this.saving.set(true);
    this.api.saveCompany(body as never).subscribe({
      next: (c) => {
        this.saving.set(false);
        this.company.patchValue(c);
        this.saved = this.company.getRawValue();
        this.company.markAsPristine();
        this.formSubmitted.set(false);
        this.brand.load(); // neue Farbe und Name sofort überall anzeigen
        this.ok('Firmendaten gespeichert.');
      },
      error: (e) => {
        this.saving.set(false);
        this.fail(e);
      },
    });
  }

  // ---------- Logo ----------

  onLogoSelected(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = ''; // dieselbe Datei später erneut wählbar
    if (!file) return;

    // Schnelle Vorprüfung im Browser; maßgeblich ist die Prüfung auf dem Server.
    if (!LOGO_TYPES.includes(file.type)) {
      this.fieldErrors.set({ logo: 'Erlaubt sind PNG, JPG und WebP.' });
      return;
    }
    if (file.size > LOGO_MAX_BYTES) {
      this.fieldErrors.set({ logo: 'Das Logo darf höchstens 1 MB groß sein.' });
      return;
    }

    this.api.uploadLogo(file).subscribe({
      next: () => {
        this.brand.load();
        this.ok('Logo gespeichert.');
      },
      error: (e) => this.fail(e),
    });
  }

  removeLogo() {
    this.api.deleteLogo().subscribe({
      next: () => {
        this.brand.load();
        this.ok('Logo entfernt.');
      },
      error: (e) => this.fail(e),
    });
  }

  // ---------- Steuersätze ----------

  /** Die abgelehnte Zeile einer Tabelle (Steuersätze, Nummernkreise): Die Eingaben bleiben stehen, das falsche Feld ist rot */
  rowError = signal<{ row: string; errors: Record<string, string> } | null>(null);

  rowText(row: string, field: string): string | undefined {
    const e = this.rowError();
    return e?.row === row ? e.errors[field] : undefined;
  }

  private failRow(row: string, e: HttpErrorResponse) {
    this.rowError.set({ row, errors: fieldErrors(e) });
    this.notify(false, httpErrorText(e, 'Speichern fehlgeschlagen.'));
  }

  saveTax(t: TaxRate) {
    this.rowError.set(null);
    this.api.saveTaxRate(t).subscribe({
      next: () => this.ok('Steuersatz gespeichert.'),
      error: (e) => this.failRow('tax' + t.id, e),
    });
  }

  addTax() {
    this.api.addTaxRate({ name: this.newTax.name, rate: Number(this.newTax.rate), active: true }).subscribe({
      next: () => {
        this.newTax = { name: '', rate: 0 };
        this.loadTaxRates();
        this.ok('Steuersatz angelegt.');
      },
      error: (e) => this.failRow('taxNew', e),
    });
  }

  // ---------- Betriebshöfe ----------

  depotDirty(d: DepotRow): boolean {
    return d.name !== d.savedName || d.address !== d.savedAddress;
  }

  /** Speichert Name und Adresse. Den Ort dazu sucht der Server, und nur wenn die Adresse neu ist. */
  saveDepot(d: DepotRow, picked?: PickedPlace) {
    d.busy = true;
    d.error = null;
    d.choices = null;
    this.depotApi.update(d.id, { name: d.name, address: d.address, ...choiceOf(picked) }).subscribe({
      next: () => {
        this.loadDepots();
        this.ok(`Betriebshof „${d.name}“ gespeichert.`);
      },
      error: (e) => {
        d.busy = false;
        if (fieldErrors(e)['name']) return this.failRow('hof' + d.id, e);
        d.error = httpErrorText(e, 'Der Betriebshof konnte nicht gespeichert werden.');
        d.choices = placeChoices(e, d.address);
      },
    });
  }

  makeDefaultDepot(d: DepotRow) {
    d.busy = true;
    this.depotApi.update(d.id, { name: d.savedName, address: d.savedAddress, is_default: true }).subscribe({
      next: () => {
        this.loadDepots();
        this.ok(`„${d.savedName}“ ist jetzt der Standard.`);
      },
      error: (e) => {
        d.busy = false;
        this.notify(false, httpErrorText(e, 'Der Standard konnte nicht geändert werden.'));
      },
    });
  }

  async removeDepot(d: DepotRow) {
    const ok = await this.confirm.ask({
      title: 'Betriebshof löschen',
      message: `„${d.savedName}“ wirklich löschen?`,
      confirmLabel: 'Löschen',
      danger: true,
    });
    if (!ok) return;
    this.depotApi.remove(d.id).subscribe({
      next: () => {
        this.loadDepots();
        this.ok('Betriebshof gelöscht.');
      },
      error: (e) => this.notify(false, httpErrorText(e, 'Der Betriebshof konnte nicht gelöscht werden.')),
    });
  }

  addDepot(picked?: PickedPlace) {
    this.newDepotBusy.set(true);
    this.newDepotError.set(null);
    this.newDepotChoices.set(null);
    this.depotApi.create({ name: this.newDepot.name.trim(), address: this.newDepot.address.trim(), ...choiceOf(picked) }).subscribe({
      next: (d) => {
        this.newDepotBusy.set(false);
        this.newDepot = { name: '', address: '' };
        this.loadDepots();
        this.ok(`Betriebshof „${d.name}“ angelegt.`);
      },
      error: (e) => {
        this.newDepotBusy.set(false);
        if (fieldErrors(e)['name']) return this.failRow('hofNew', e);
        this.newDepotError.set(httpErrorText(e, 'Der Betriebshof konnte nicht angelegt werden.'));
        this.newDepotChoices.set(placeChoices(e, this.newDepot.address.trim()));
      },
    });
  }

  // ---------- Nummernkreise ----------

  saveRange(r: NumberRange) {
    this.rowError.set(null);
    this.api.saveNumberRange(r).subscribe({
      next: () => {
        this.loadRanges();
        this.ok(`Nummernkreis „${r.label}“ gespeichert.`);
      },
      error: (e) => {
        this.failRow('nr' + r.id, e);
      },
    });
  }

  private ok(text: string) {
    this.fieldErrors.set({});
    this.notify(true, text);
  }

  private fail(err: HttpErrorResponse) {
    const errors: Record<string, string[]> = err.error?.errors ?? {};
    this.fieldErrors.set(Object.fromEntries(Object.entries(errors).map(([k, v]) => [k, v[0]])));
    this.notify(false, httpErrorText(err, 'Speichern fehlgeschlagen.'));
  }

  /** Meldung ganz oben zeigen UND dorthin scrollen: "Speichern" sitzt unten in der Tastenleiste. */
  private notify(ok: boolean, text: string) {
    this.message.set({ ok, text });
    this.host.nativeElement.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
}
