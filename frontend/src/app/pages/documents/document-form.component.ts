import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, ElementRef, OnInit, computed, effect, inject, signal, viewChild } from '@angular/core';
import { AbstractControl, FormArray, FormBuilder, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { EmptyDateDirective } from '../../shared/empty-date.directive';
import { BackNavigation } from '../../core/back-navigation.service';
import { AuthService } from '../../core/auth.service';
import { ConfirmService } from '../../core/confirm.service';
import { ListMemory } from '../../core/list-memory.service';
import { CustomerService } from '../../core/customer.service';
import { BusDocument, DocumentInput, DocumentService, DocumentTypeInfo, DocumentTypeValue, OpenOrder, PriceMode, TripSuggestion, TripKindValue } from '../../core/document.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { PricingService, PricingSettings } from '../../core/pricing.service';
import { SettingsService, TaxRate } from '../../core/settings.service';
import { PrintPreviewService } from '../../core/print-preview.service';
import { CustomerNameComponent } from '../../shared/customer-name.component';
import { HelpLinkComponent } from '../../help/help-link.component';
import { RouteLineComponent } from '../../shared/route-line.component';
import { CalcLine, deductionNote, formatAmount, formatCents, summarize } from './document-calc';
import { DayRateLine, DayRateSuggestion, suggestDayRate } from './day-rate-suggestion';
import { documentLine } from './document-line';
import { chainLine, chainStep, finalizeText } from './document-chain';
import { DocumentAction, documentNextAction } from './document-next-action';
import { DocumentContactsComponent } from './document-contacts.component';
import { DocumentPaymentsComponent } from './document-payments.component';
import { DocumentSheetComponent } from './document-sheet.component';
import { lineGroupTitle } from './line-group';

interface PickedCustomer {
  id: string;
  display_name: string;
  customer_number: string;
  company_name?: string | null;
  first_name?: string | null;
  last_name?: string | null;
  postal_code?: string | null;
  city?: string | null;
}

/** Belegarten mit Pflichtfeld „Abreise“ */
const needsServiceDate = (type: unknown): boolean => ['angebot', 'auftragsbestaetigung', 'rechnung'].includes(String(type));

/**
 * Beleg anlegen und bearbeiten (Angebot, Auftragsbestätigung, Anzahlungs- und Schlussrechnung).
 * Formular-Muster: docs/ClaudeCodePatterns/EditFormPattern.md.
 *
 * Ein Entwurf ist frei bearbeitbar. „Festschreiben“ vergibt die Nummer und sperrt den Beleg (GoBD): Danach zeigt dieselbe
 * Seite den Beleg nur noch an, mit den Aktionen Folgebeleg und Stornieren.
 */
@Component({
  selector: 'app-document-form',
  imports: [DatePipe, ReactiveFormsModule, RouterLink, CustomerNameComponent, HelpLinkComponent, DocumentPaymentsComponent, DocumentContactsComponent, RouteLineComponent, EmptyDateDirective, DocumentSheetComponent],
  templateUrl: './document-form.component.html',
  host: { class: 'form-page form-page-record' },
})
export class DocumentFormComponent implements OnInit {
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private api = inject(DocumentService);
  private customers = inject(CustomerService);
  private settings = inject(SettingsService);
  private pricingApi = inject(PricingService);
  private fb = inject(FormBuilder);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private backNav = inject(BackNavigation);
  private auth = inject(AuthService);
  private confirm = inject(ConfirmService);
  private memory = inject(ListMemory);
  private printPreview = inject(PrintPreviewService);

  /** Festschreiben und Stornieren: nur Administrator und Buchhaltung (der Server prüft zusätzlich). */
  canFinalize = computed(() => ['admin', 'buchhaltung'].includes(this.auth.user()?.role ?? ''));
  /** Die Streckenplanung sehen nur Administrator und Disponent: Nur ihnen zeigt das neue Angebot den Hinweis darauf. */
  canPlan = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  id: string | null = null;
  doc = signal<BusDocument | null>(null);
  types = signal<DocumentTypeInfo[]>([]);
  taxRates = signal<TaxRate[]>([]);
  /** Preiseinstellungen: liefern die Fahrtarten und den Steuersatz je Fahrtart. Fehlen sie (kein Recht, Fehler), bleibt der Satz Handarbeit. */
  pricing = signal<PricingSettings | null>(null);
  tripKinds = computed(() => this.pricing()?.trip_kinds ?? []);
  message = signal<{ ok: boolean; text: string; list?: string[] } | null>(null);
  loading = signal(false);
  saving = signal(false);
  working = signal(false);
  formSubmitted = signal(false);

  // Kundenauswahl: Suchfeld mit Trefferliste, solange noch kein Kunde gewählt ist.
  customer = signal<PickedCustomer | null>(null);
  customerQuery = signal('');
  customerHits = signal<PickedCustomer[]>([]);
  private customerTimer?: ReturnType<typeof setTimeout>;

  readonly formatCents = formatCents;
  /** Betrag mit umgekehrtem Vorzeichen: Ein Abzug von 357 € steht als „−357,00 €“, bei einem Storno (negativ) als positiver Betrag. */
  minus = (v: string) => formatCents(-Math.round(Number(v) * 100));
  readonly amount = formatAmount;
  readonly deductionNote = deductionNote;

  form = this.fb.nonNullable.group({
    type: ['angebot' as DocumentTypeValue, Validators.required],
    customer_id: ['' as string, Validators.required],
    subject: [''],
    document_date: [''],
    price_mode: ['fest' as PriceMode],
    // Pflicht je nach Belegart (wie auf dem Server, DocumentType::requiresServiceDate)
    service_date_from: ['', (c: AbstractControl) => (needsServiceDate(c.parent?.get('type')?.value) && !c.value ? { required: true } : null)],
    service_date_to: [''],
    payment_term_days: [null as number | null],
    intro_text: [''],
    footer_text: [''],
    notes: [''],
    lines: new FormArray<FormGroup>([]),
  });

  private tick = signal(0);
  /** Summen-Vorschau; maßgeblich ist, was der Server beim Speichern berechnet. */
  totals = computed(() => {
    this.tick();
    return summarize(this.lines.getRawValue() as CalcLine[]);
  });

  /** Abgezogene Anzahlungen (Schlussrechnung), vom Server beim Speichern und Festschreiben bestimmt. */
  deductions = computed(() => this.doc()?.deductions ?? []);
  /** Abzug in Cent. Beim Festgeschriebenen gilt der gespeicherte Stand. */
  private deductionCents(field: 'net' | 'tax' | 'gross'): number {
    return this.deductions().reduce((sum, d) => sum + Math.round(Number(d[field]) * 100), 0);
  }
  deductionNet = computed(() => this.deductionCents('net'));
  deductionTax = computed(() => this.deductionCents('tax'));
  deductionGross = computed(() => this.deductionCents('gross'));
  /** Unterwegs bar Gezahltes (vom Server aus den übernommenen Positionen bestimmt) */
  cash = computed(() => Math.round(Number(this.doc()?.cash_paid ?? 0) * 100));
  /** Zu zahlen: Brutto der Vorschau minus Anzahlungen und Barzahlung. */
  payable = computed(() => this.totals().gross - this.deductionGross() - this.cash());
  /** Mehr angezahlt als berechnet: Die Rechnung weist ein Guthaben aus. */
  hasCredit = computed(() => this.typeValue() === 'rechnung' && (this.deductions().length > 0 || this.cash() > 0) && this.payable() < 0);

  /** Häkchen zu den Anzahlungen; der Server prüft sie beim Festschreiben. */
  acceptPartial = signal(false);
  openAdvances = computed(() => this.doc()?.advance_check?.open ?? []);
  openRefunds = computed(() => this.doc()?.advance_check?.refunds ?? []);
  /** Festschreiben geht erst, wenn jede offene Anzahlung geklärt ist (der Server prüft es ebenfalls). */
  advanceBlocks = computed(() => !this.readonly() && this.openAdvances().some((a) => a.state !== 'teilweise' || !this.acceptPartial()));

  // ---------- Aus der Fahrt (Rückerfassung) ----------
  /** „Ohne Fahrtwerte abrechnen“; der Server prüft es beim Festschreiben. */
  skipTrips = signal(false);
  tripCheck = computed(() => {
    const t = this.doc()?.trip_check;
    return t && (t.open_orders.length || t.suggestions.length || t.hints.length) ? t : null;
  });
  tripBlocks = computed(() => !this.readonly() && !!this.tripCheck()?.open_orders.length && !this.skipTrips());
  finalizeBlocked = computed(() => this.advanceBlocks() || this.tripBlocks());
  /** Fahrt ins Ausland noch nicht aufgeteilt (nur ein Hinweis, keine Sperre) */
  abroadOpen = computed(() => !this.readonly() && !!this.tripCheck()?.suggestions.some((s) => s.kind === 'abroad'));

  openReport(orderId: string, status?: string) {
    // Ohne Bus und Fahrer gibt es noch keine Rückerfassung
    void this.router.navigate(status === 'entwurf' ? ['/fahrtauftraege', orderId] : ['/fahrtauftraege', orderId, 'rueckerfassung']);
  }

  /** Vorschlag übernehmen. Offene Änderungen werden zuerst gespeichert, damit nichts verloren geht. */
  takeSuggestion(s: TripSuggestion, input: string) {
    const amount = input === '' ? undefined : Number(input);
    const abroad = s.kind === 'abroad';
    if ((abroad || (s.kind !== 'km' && s.net === null)) && !(amount! > 0)) {
      this.notify(false, abroad ? 'Bitte zuerst die Kilometer im Ausland eintragen.' : 'Bitte zuerst den Betrag bei „' + s.title + '“ eintragen.');
      return;
    }
    const run = () => {
      this.working.set(true);
      this.api.takeTripLine(this.id!, s.ref, amount ? (abroad ? { km: amount } : { price: amount }) : {}).subscribe({
        next: (d) => {
          this.working.set(false);
          this.message.set(null);
          this.apply(d);
        },
        error: (e: HttpErrorResponse) => {
          this.working.set(false);
          this.fail(e, 'Übernehmen fehlgeschlagen.');
        },
      });
    };
    if (this.form.dirty) this.save(run);
    else run();
  }

  /** Neue Rechnung: Aufträge des gewählten Kunden, aus denen sie besser entsteht */
  openOrders = signal<OpenOrder[]>([]);

  readonly = computed(() => this.doc()?.status === 'festgeschrieben');
  cancelled = computed(() => !!this.doc()?.cancelled_by_id);
  typeInfo = computed(() => this.types().find((t) => t.value === (this.doc()?.type ?? this.form.controls.type.value)));
  /** Beim Anlegen sind alle Arten außer der Gutschrift wählbar (die entsteht nur durch Storno). */
  /** Storno entsteht nur beim Stornieren, die Anzahlungsrechnung nur aus der Auftragsbestätigung. */
  creatable = computed(() => this.types().filter((t) => t.value !== 'gutschrift' && t.value !== 'anzahlung'));
  canCancel = computed(() => {
    const d = this.doc();
    // Eine abgezogene Anzahlung lässt sich erst nach dem Storno der Rechnung stornieren
    return !!d && this.readonly() && !this.cancelled() && !!this.typeInfo()?.invoice && d.type !== 'gutschrift' && !d.payment?.settled_by && this.canFinalize();
  });
  /** Aktionen der rechten Spalte an einem festgeschriebenen Beleg: E-Rechnung und Stornieren */
  sideActions = computed(() => this.readonly() && (!!this.typeInfo()?.invoice || this.canCancel()));
  journeyCancelled = computed(() => this.doc()?.journey?.state === 'abgesagt');
  /** Belege der Planung (nicht Rechnung und Storno): Bei einer abgesagten Reise gesperrt, der Server prüft es ebenfalls. */
  blockedByCancellation = computed(() => this.journeyCancelled() && ['angebot', 'auftragsbestaetigung', 'anzahlung'].includes(this.doc()?.type ?? ''));
  /** Die möglichen Folgebelege; bei einer abgesagten Reise nur noch Verweise auf vorhandene. */
  followUpTypes = computed(() => {
    const d = this.doc();
    let types = this.typeInfo()?.convertible_to ?? [];
    // Nach der festgeschriebenen Rechnung gibt es keine neue Anzahlung mehr: Sie würde nie abgezogen.
    if (d?.existing_followups?.['rechnung']?.status === 'festgeschrieben') types = types.filter((t) => t !== 'anzahlung' || d.existing_followups?.[t]);
    return this.journeyCancelled() ? types.filter((t) => d?.existing_followups?.[t]) : types;
  });
  /** Welcher Folgebeleg ist der nächste Schritt (gefüllte Taste)? Die Anzahlung ist freiwillig und nie die Haupttaste. */
  mainFollowUp = computed<DocumentTypeValue | null>(() => {
    const type = this.doc()?.type;
    const main = type === 'angebot' ? 'auftragsbestaetigung' : type === 'auftragsbestaetigung' ? 'rechnung' : null;
    return main && this.followUpTypes().includes(main) && !this.doc()?.existing_followups?.[main] ? main : null;
  });
  /** Die vorhandene Anzahlungsrechnung einer festgeschriebenen Auftragsbestätigung (je Auftrag gibt es nur eine). */
  advance = computed(() => {
    const d = this.doc();
    if (d?.type !== 'auftragsbestaetigung' || d.status !== 'festgeschrieben' || this.cancelled() || this.journeyCancelled()) return null;
    return d.existing_followups?.['anzahlung'] ?? null;
  });
  /** Beleg ohne Reise, festgeschrieben: Satz und Taste aus der Belegkette. */
  chainStep = computed(() => {
    const d = this.doc();
    if (!d?.chain || d.status === 'entwurf') return null;
    const date = d.service_date_to ?? d.service_date_from;
    return chainStep(d.chain, d.id, { canBook: this.canFinalize(), tripOver: !date || date.slice(0, 10) < new Date().toLocaleDateString('sv-SE') });
  });
  /** Kurzer Hinweis zum nächsten Schritt im Kasten, wenn es dafür keine Taste gibt. */
  nextStep = computed(() => {
    const d = this.doc();
    if (!d || (!d.journey && d.status !== 'entwurf') || this.cancelled() || this.journeyCancelled() || d.type === 'gutschrift') return null;
    if (d.status === 'entwurf' && this.advanceBlocks()) return 'Klären Sie zuerst die Anzahlung (Kasten „Anzahlung klären“ darunter).';
    if (d.status === 'entwurf' && this.tripBlocks()) return 'Erfassen Sie zuerst die Fahrt (Kasten „Aus der Fahrt“ darunter).';
    if (d.status === 'entwurf' && this.abroadOpen()) return 'Fahrt ins Ausland: Teilen Sie zuerst im Kasten „Aus der Fahrt“ auf, sonst wird die ganze Fahrt versteuert.';
    if (d.status === 'entwurf' && !d.journey && !this.canFinalize()) return 'Der Beleg ist fertig zum Festschreiben. Das machen Administrator oder Buchhaltung.';
    if (d.status === 'entwurf') return 'Kunden wählen, Positionen prüfen und den Beleg festschreiben.';
    // Was es aus diesem Beleg schon gibt (Auftragsbestätigung), ist kein nächster Schritt mehr
    const next = this.followUpTypes().filter((t) => !d.existing_followups?.[t]);
    if (this.advance()) return null; // dafür steht ein eigener Satz mit Verweis im Linienplan
    if (d.type === 'auftragsbestaetigung' && next.includes('anzahlung')) return 'Wenn Sie eine Anzahlung verlangen möchten: „Anzahlungsrechnung erstellen“ (Taste oben rechts). Das ist freiwillig.';
    return next.length ? `${next.map((t) => this.typeLabel(t)).join(' oder ')} erstellen (Tasten oben rechts).` : null;
  });
  /** Die eine Taste im Kasten „Nächster Schritt“, mit Reise aus deren Stand, ohne Reise aus der Belegkette. */
  panelAction(): DocumentAction | null {
    const d = this.doc();
    if (!d) return null;
    if (!d.journey && d.status !== 'entwurf') return this.chainStep()?.action ?? null;
    const action = documentNextAction({
      type: d.type,
      draft: d.status === 'entwurf',
      blocked: this.cancelled() || this.blockedByCancellation() || d.type === 'gutschrift' || (d.status !== 'entwurf' && this.journeyCancelled()),
      dirty: this.form.dirty,
      hasCustomer: !!this.form.getRawValue().customer_id,
      canFinalize: this.canFinalize(),
      finalizeBlocked: this.finalizeBlocked(),
      abroadOpen: this.abroadOpen(),
      canPlan: this.canPlan(),
      orderMissing: this.followUpTypes().includes('auftragsbestaetigung') && !d.existing_followups?.['auftragsbestaetigung'],
      tripOrders: d.journey?.trip_orders,
      paymentState: d.payment?.state,
    });
    // Ohne Reise sagt der Satz auch, was erst nach dem Festschreiben geht
    return action?.kind === 'finalize' && !d.journey ? { ...action, text: finalizeText(d.type) } : action;
  }

  doPanelAction({ kind, target }: DocumentAction) {
    if (kind === 'open') this.openDocument(target!.id, null, target!.fragment);
    else if (kind === 'invoice') void this.convertTo('rechnung');
    else if (kind === 'save') this.save();
    else if (kind === 'finalize') void this.finalize();
    else if (kind === 'order') void this.convertTo('auftragsbestaetigung');
    else if (kind === 'trips') void this.router.navigate(['/fahrtauftraege'], { queryParams: { journey_id: this.doc()!.journey!.id } });
    else if (kind === 'pay') this.startPayment();
    else {
      const field = document.getElementById('customerSearch');
      field?.focus({ preventScroll: true });
      field?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    }
  }

  private payments = viewChild(DocumentPaymentsComponent);
  paymentFormOpen = () => !!this.payments()?.formOpen();
  private contacts = viewChild(DocumentContactsComponent);
  /** Ein Eingabeformular auf der Seite ist offen: Dann ist seine Taste die gefüllte, nicht die im Kasten. */
  entryFormOpen = () => this.paymentFormOpen() || !!this.contacts()?.formOpen();

  /** „Zahlung erfassen“ im Kasten: Formular gleich öffnen (offene Eingaben bleiben) und dorthin springen. */
  private startPayment() {
    const payments = this.payments();
    if (payments && !payments.formOpen()) payments.openForm();
    document.getElementById('zahlungen')?.scrollIntoView({ behavior: 'smooth', block: 'start' });
  }

  /** Die Haltestellen für den Linienplan, aus der Reise oder aus der Belegkette. */
  line = computed(() => {
    const d = this.doc();
    return d?.journey ? documentLine(d.journey, d.id, d.payment) : chainLine(d?.chain ?? []);
  });

  /**
   * Was jetzt dran ist: Diese Taste ist gefüllt (Formular-Muster). Entwurf: speichern, solange etwas offen ist, sonst
   * festschreiben. Festgeschrieben: aus dem Angebot die Auftragsbestätigung machen; bei offenen Rechnungen die Zahlung (steht
   * im Abschnitt „Zahlungen“); sonst drucken.
   */
  nextAction(): 'save' | 'finalize' | 'followup' | 'pay' | 'print' {
    if (!this.readonly()) {
      return this.id && !this.form.dirty && this.canFinalize() && !this.blockedByCancellation() && !this.finalizeBlocked() && !this.abroadOpen() ? 'finalize' : 'save';
    }
    const d = this.doc();
    if (this.chainStep()?.done) return 'print';
    if (!this.cancelled() && this.mainFollowUp()) return 'followup';
    const state = d?.payment?.state;
    if (this.canFinalize() && !d?.payment?.settled_by && (state === 'offen' || state === 'teilweise' || state === 'guthaben')) return 'pay';
    return 'print';
  }

  // ---------- Details einer Position (aufklappbar) ----------

  private openLines = new WeakMap<FormGroup, boolean>();

  /** Offen, wenn von Hand geöffnet. Fehlt bei 0 % auf einer Rechnung der Pflicht-Hinweis, ist die Zeile von selbst offen. */
  detailsOpen(g: FormGroup): boolean {
    return this.openLines.get(g) ?? (!this.readonly() && this.isInvoiceType() && this.isZeroRate(g) && !g.getRawValue()['tax_note']);
  }

  toggleDetails(g: FormGroup) {
    this.openLines.set(g, !this.detailsOpen(g));
  }

  /** Was in den zugeklappten Details steht, in einer Zeile: Beschreibung, Fahrtart, Steuerhinweis. */
  lineSummary(g: FormGroup): string {
    const v = g.getRawValue();
    const kind = this.tripKinds().find((k) => k.value === v['trip_kind'])?.label;
    return [String(v['description'] ?? '').replace(/\s+/g, ' ').trim(), kind, v['tax_note']].filter(Boolean).join(' · ');
  }

  isInvoiceType = computed(() => !!this.types().find((t) => t.value === this.typeValue())?.invoice);
  typeValue = signal<DocumentTypeValue>('angebot');

  /** Steuersätze der Einstellungen. Ein Satz, der dort nicht (mehr) steht, bleibt an seiner Position wählbar. */
  taxOptions(current: number | string | null): { rate: number; label: string }[] {
    const opts = this.taxRates()
      .filter((t) => t.active)
      .map((t) => ({ rate: Number(t.rate), label: `${t.name} (${Number(t.rate)} %)` }));
    const cur = Number(current);
    if (current !== null && current !== '' && !opts.some((o) => o.rate === cur)) opts.push({ rate: cur, label: `${cur} %` });
    return opts;
  }

  get lines(): FormArray<FormGroup> {
    return this.form.controls.lines;
  }

  newLine(defaults?: Partial<{ title: string; description: string; quantity: number; unit: string; trip_kind: TripKindValue | null; unit_price: number; tax_rate: number; tax_note: string; journey_section_id: string | null; vehicle_type: string | null; source_ref: string | null }>) {
    return this.fb.nonNullable.group({
      title: [defaults?.title ?? '', Validators.required],
      description: [defaults?.description ?? ''],
      quantity: [defaults?.quantity ?? 1, [Validators.required, (c: { value: unknown }) => (Number(c.value) === 0 ? { zero: true } : null)]],
      unit: [defaults?.unit ?? 'Stk'],
      trip_kind: [(defaults?.trip_kind ?? null) as TripKindValue | null],
      unit_price: [defaults?.unit_price ?? 0, Validators.required],
      tax_rate: [defaults?.tax_rate ?? this.defaultRate(), Validators.required],
      tax_note: [defaults?.tax_note ?? ''],
      // Gehören zur Strecke der Reise und werden nur durchgereicht (Server setzt sie)
      journey_section_id: [defaults?.journey_section_id ?? null],
      vehicle_type: [defaults?.vehicle_type ?? null],
      source_ref: [defaults?.source_ref ?? null],
    });
  }

  /** Der Steuersatz, den die Einstellungen für eine Fahrtart vorsehen (Regelsatz, Linie, Schule). Null, wenn sie nicht geladen sind. */
  private rateForKind(kind: TripKindValue | null): number | null {
    const p = this.pricing();
    if (!p) return null;
    return Number(kind === 'linie' ? p.tax_rate_line : kind === 'schule' ? p.tax_rate_school : p.tax_rate);
  }

  /**
   * Die Fahrtart wurde gewählt: Der Steuersatz folgt ihr (Gelegenheitsverkehr Regelsatz, Linie und Schule ihr Satz).
   * „Keine Angabe“ lässt den Satz unverändert. Der Satz bleibt danach von Hand änderbar; abweichende Sätze zeigt der Server als Hinweis.
   */
  onKindChange(g: FormGroup) {
    const kind = g.value.trip_kind as TripKindValue | null;
    const rate = kind === null || kind === 'sonstig' ? null : this.rateForKind(kind);
    if (rate !== null && !Number.isNaN(rate)) g.patchValue({ tax_rate: rate });
  }

  private defaultRate(): number {
    const regular = this.taxRates().find((t) => t.active && Number(t.rate) === 19) ?? this.taxRates().find((t) => t.active);
    return regular ? Number(regular.rate) : 19;
  }

  constructor() {
    effect((onCleanup) => {
      const customerId = this.customer()?.id;
      this.openOrders.set([]);
      if (this.doc() || !customerId || this.typeValue() !== 'rechnung') return;
      // Nur ein Hinweis: Schlägt die Abfrage fehl, bleibt das Formular wie gewohnt nutzbar
      const request = this.api.openOrders(customerId).subscribe({ next: (list) => this.openOrders.set(list), error: () => this.openOrders.set([]) });
      onCleanup(() => request.unsubscribe());
    });
  }

  ngOnInit() {
    this.api.types().subscribe((t) => this.types.set(t));
    this.settings.getTaxRates().subscribe((r) => this.taxRates.set(r));
    // Fahrtarten und Sätze je Fahrtart; ohne Zugriff (oder bei einem Fehler) bleibt die Auswahl leer und der Satz Handarbeit.
    this.pricingApi.get().subscribe({ next: (p) => this.pricing.set(p), error: () => this.pricing.set(null) });

    this.form.valueChanges.subscribe(() => {
      this.tick.update((n) => n + 1);
      this.typeValue.set(this.form.controls.type.value);
    });

    // Nur eine Änderung durch den Benutzer löst den Vorschlag aus (beim Laden setzt apply() ohne Ereignis)
    for (const date of [this.form.controls.service_date_from, this.form.controls.service_date_to]) {
      date.valueChanges.subscribe(() => this.datesTouched.set(true));
    }

    // Aus einem Beleg wird ein anderer (Folgebeleg, Storno): Die Adresse wechselt, die Seite bleibt dieselbe
    // Komponente. Deshalb auf die Adresse hören, nicht nur beim Start laden.
    this.route.paramMap.subscribe((p) => this.open(p.get('id')));
  }

  /** Beleg `id` laden, oder ein leeres Formular für einen neuen Beleg zeigen. */
  private open(id: string | null) {
    this.id = id;
    this.message.set(null);
    this.formSubmitted.set(false);
    this.datesTouched.set(false);
    this.acceptPartial.set(false);
    this.skipTrips.set(false);
    this.doc.set(null);
    this.customer.set(null);
    this.customerQuery.set('');
    this.customerHits.set([]);
    this.form.enable({ emitEvent: false });
    this.form.reset(undefined, { emitEvent: false });
    this.lines.clear({ emitEvent: false });

    if (id) {
      // Der Rücksprung zur Liste landet auf diesem Beleg (Folgebeleg und Storno wechseln die Adresse, also folgt die Markierung).
      this.memory.follow('belege', id, true);
      this.load(id);
      return;
    }
    const type = this.route.snapshot.queryParamMap.get('type') as DocumentTypeValue | null;
    if (type) this.form.controls.type.setValue(type, { emitEvent: false });
    this.typeValue.set(this.form.controls.type.value);
    this.addLine();
    this.form.markAsPristine();
    this.tick.update((n) => n + 1);
  }

  // ---------- Laden ----------

  private load(id: string) {
    this.loading.set(true);
    this.api.get(id).subscribe({
      next: (d) => {
        this.loading.set(false);
        this.apply(d);
      },
      error: () => {
        this.loading.set(false);
        this.router.navigate(['/belege']);
      },
    });
  }

  /** Server-Stand ins Formular übernehmen. */
  /** Link „Zahlungseingang erfassen“: nach dem Anzeigen zum Abschnitt „Zahlungen“ springen (er steht unter dem Formular). */
  private revealPayments() {
    if (this.route.snapshot.fragment !== 'zahlungen') return;
    // Erst wenn Formular und Zahlungsliste stehen, stimmt die Stelle
    setTimeout(() => this.host.nativeElement.querySelector('#zahlungen')?.scrollIntoView({ block: 'start', behavior: 'smooth' }), 400);
  }

  private apply(d: BusDocument) {
    this.datesTouched.set(false);
    this.doc.set(d);
    this.revealPayments();
    this.customer.set(d.customer ? { id: d.customer.id, display_name: d.customer.display_name, customer_number: d.customer.customer_number } : null);
    this.lines.clear({ emitEvent: false });
    for (const l of d.lines ?? []) {
      this.lines.push(
        this.newLine({
          title: l.title, description: l.description ?? '', quantity: Number(l.quantity), unit: l.unit, trip_kind: l.trip_kind ?? null,
          unit_price: Number(l.unit_price), tax_rate: Number(l.tax_rate), tax_note: l.tax_note ?? '',
          journey_section_id: l.journey_section_id ?? null, vehicle_type: l.vehicle_type ?? null, source_ref: l.source_ref ?? null,
        }),
        { emitEvent: false },
      );
    }
    this.form.patchValue(
      {
        type: d.type,
        customer_id: d.customer_id ?? '',
        subject: d.subject ?? '',
        document_date: d.document_date ?? '',
        service_date_from: d.service_date_from ?? '',
        service_date_to: d.service_date_to ?? '',
        payment_term_days: d.payment_term_days,
        price_mode: d.price_mode ?? 'fest',
        intro_text: d.intro_text ?? '',
        footer_text: d.footer_text ?? '',
        notes: d.notes ?? '',
      },
      { emitEvent: false },
    );
    this.typeValue.set(d.type);
    if (d.status === 'festgeschrieben') {
      this.form.disable({ emitEvent: false });
    } else {
      this.form.enable({ emitEvent: false });
      this.form.controls.type.disable({ emitEvent: false }); // die Belegart steht nach dem Anlegen fest
    }
    this.form.markAsPristine();
    this.tick.update((n) => n + 1);
  }

  /** Nach einer Zahlungsbuchung: Zahlstand des Belegs neu holen (nur dieser Teil, das Formular bleibt unberührt). */
  refreshPayment() {
    const id = this.id;
    if (!id) return;
    this.api.get(id).subscribe((d) => this.doc.update((cur) => (cur ? { ...cur, payment: d.payment, chain: d.chain, existing_followups: d.existing_followups, einvoice_format: d.einvoice_format } : cur)));
  }

  /** Der Kasten „Anzahlung klären“ zeigt den heutigen Stand, auch wenn sich die Anzahlung inzwischen geändert hat. */
  private refreshAdvances() {
    const id = this.id;
    if (!id) return;
    this.api.get(id).subscribe((d) => this.doc.update((cur) => (cur ? { ...cur, advance_check: d.advance_check, deductions: d.deductions, trip_check: d.trip_check, cash_paid: d.cash_paid } : cur)));
  }

  // ---------- Kunde ----------

  onCustomerSearch(q: string) {
    this.customerQuery.set(q);
    clearTimeout(this.customerTimer);
    if (q.trim().length < 2) {
      this.customerHits.set([]);
      return;
    }
    this.customerTimer = setTimeout(() => {
      this.customers.list({ q: q.trim(), type: '', archived: false, page: 1, sort: 'name', dir: 'asc' }).subscribe((p) =>
        this.customerHits.set(p.data.slice(0, 8).map((c) => ({
          id: c.id, display_name: c.display_name, customer_number: c.customer_number, company_name: c.company_name,
          first_name: c.first_name, last_name: c.last_name, postal_code: c.postal_code, city: c.city,
        }))),
      );
    }, 300);
  }

  pickCustomer(c: PickedCustomer) {
    this.customer.set(c);
    this.form.controls.customer_id.setValue(c.id);
    this.form.controls.customer_id.markAsDirty();
    this.customerQuery.set('');
    this.customerHits.set([]);
  }

  clearCustomer() {
    this.customer.set(null);
    this.form.controls.customer_id.setValue('');
    this.form.controls.customer_id.markAsDirty();
  }

  // ---------- Strecken der Reise ----------

  /**
   * Strecken plant man auf der Reise (Seite „Reise“), nicht im Beleg: Dort hinzufügen, ändern, entfernen, danach „Angebot aktualisieren“.
   * Der Beleg zeigt sie nur, und nur ein Entwurf mit Reise verweist dorthin.
   */
  canEditSections = computed(() => !this.readonly() && !!this.doc()?.journey && !this.journeyCancelled());

  /** Überschrift über der Position `i`, wenn mit ihr eine neue Strecke beginnt. */
  groupHeader(i: number): string | null {
    return lineGroupTitle(this.doc()?.journey?.sections, this.lines.getRawValue(), i);
  }

  // ---------- Positionen ----------

  addLine() {
    this.lines.push(this.newLine());
    this.form.markAsDirty();
  }

  async removeLine(i: number) {
    const title = this.lines.at(i).value.title;
    if (title) {
      const ok = await this.confirm.ask({ title: 'Position entfernen', message: `„${title}“ aus dem Beleg entfernen?`, confirmLabel: 'Entfernen' });
      if (!ok) return;
    }
    this.lines.removeAt(i);
    this.form.markAsDirty();
  }

  /** Netto der Position i in Cent (0, solange die Vorschau noch nachrechnet). */
  lineNet(i: number): number {
    return this.totals().lineNet[i] ?? 0;
  }

  isZeroRate(g: FormGroup): boolean {
    return Number(g.value.tax_rate) === 0;
  }

  lineInvalid(i: number, field: string): boolean {
    return this.formSubmitted() && this.lines.at(i).get(field)!.invalid;
  }

  // ---------- Hinweis zur Tagespauschale ----------

  private datesTouched = signal(false);

  /** Nur im Angebotsentwurf, nachdem Abreise oder Rückkehr geändert wurden. */
  dayRate(): DayRateSuggestion | null {
    if (!this.datesTouched() || this.readonly() || (this.doc()?.type ?? this.typeValue()) !== 'angebot') return null;
    const v = this.form.getRawValue();
    return suggestDayRate(v.lines as DayRateLine[], v.service_date_from, v.service_date_to);
  }

  dateRequired(): boolean {
    return needsServiceDate(this.doc()?.type ?? this.typeValue());
  }

  invalid(name: 'customer_id' | 'service_date_from'): boolean {
    return this.formSubmitted() && this.form.controls[name].invalid;
  }

  // ---------- Speichern ----------

  private body(): DocumentInput {
    const v = this.form.getRawValue();
    const empty = (s: string) => (s === '' ? null : s);
    return {
      ...(this.id ? {} : { type: v.type }),
      customer_id: empty(v.customer_id),
      subject: empty(v.subject),
      intro_text: empty(v.intro_text),
      footer_text: empty(v.footer_text),
      notes: empty(v.notes),
      document_date: empty(v.document_date),
      service_date_from: empty(v.service_date_from),
      service_date_to: empty(v.service_date_to),
      price_mode: v.price_mode,
      payment_term_days: v.payment_term_days === null || (v.payment_term_days as unknown) === '' ? null : Number(v.payment_term_days),
      lines: (v.lines as Record<string, string | number | null>[]).map((l) => ({
        title: String(l['title']),
        description: l['description'] === '' ? null : String(l['description']),
        quantity: Number(l['quantity']),
        unit: String(l['unit'] || 'Stk'),
        trip_kind: (l['trip_kind'] || null) as TripKindValue | null,
        unit_price: Number(l['unit_price']),
        tax_rate: Number(l['tax_rate']),
        tax_note: l['tax_note'] === '' ? null : String(l['tax_note']),
        journey_section_id: l['journey_section_id'] ? String(l['journey_section_id']) : null,
        vehicle_type: l['vehicle_type'] ? String(l['vehicle_type']) : null,
        source_ref: l['source_ref'] ? String(l['source_ref']) : null,
      })),
    };
  }

  /** Speichern. Nach Erfolg läuft optional `then` weiter (z. B. Festschreiben). */
  save(then?: () => void) {
    this.formSubmitted.set(true);
    if (this.form.invalid) {
      this.notify(false, 'Bitte die markierten Felder korrigieren.');
      return;
    }
    this.saving.set(true);
    const req = this.id ? this.api.update(this.id, this.body()) : this.api.create(this.body());
    req.subscribe({
      next: (d) => {
        this.saving.set(false);
        if (!this.id) {
          this.form.markAsPristine(); // gespeichert: beim Wechsel zum neuen Beleg nicht nachfragen
          this.router.navigate(['/belege', d.id]);
          return;
        }
        this.apply(d);
        this.formSubmitted.set(false);
        if (then) then();
        else this.notify(true, 'Gespeichert.');
      },
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.fail(e, 'Speichern fehlgeschlagen.');
      },
    });
  }

  /** „Zurück“ oben. Nach ungespeicherten Änderungen fragt `canLeave`. */
  back() {
    void this.backNav.back('/belege');
  }

  /** Strg+S, Warnung beim Neuladen und Rückfrage beim Verlassen (Formular-Muster). */
  canLeave = useFormPage({
    unsaved: () => !this.readonly() && this.form.dirty,
    save: () => {
      if (!this.readonly() && !this.loading() && !this.saving() && !this.working() && (!this.id || this.form.dirty)) this.save();
    },
  });

  /**
   * Verweis auf einen anderen Beleg. Die Seite bleibt dabei dieselbe Komponente, die Rückfrage der Route greift also nicht:
   * Deshalb hier fragen. Mit Strg oder mittlerer Taste öffnet der Browser den Verweis wie gewohnt.
   */
  async openDocument(id: string, event: MouseEvent | null, fragment?: string) {
    if (event?.ctrlKey || event?.metaKey || event?.shiftKey) return;
    event?.preventDefault();
    if (id !== this.id && (await this.canLeave())) void this.router.navigate(['/belege', id], { fragment });
  }

  /** „Rechnung zu diesem Auftrag“: vorhandenen Entwurf öffnen oder aus dem Auftrag anlegen. */
  async invoiceFromOrder(order: OpenOrder) {
    // Ohne eingetragene Position geht nichts verloren, dann wird nicht nachgefragt
    if (!this.lines.getRawValue().some((l) => l['title'])) this.form.markAsPristine();
    if (!(await this.canLeave())) return;
    this.form.markAsPristine();
    if (order.invoice_draft_id) {
      void this.router.navigate(['/belege', order.invoice_draft_id]);
      return;
    }
    this.working.set(true);
    this.api.convert(order.id, 'rechnung').subscribe({
      next: (d) => {
        this.working.set(false);
        void this.router.navigate(['/belege', d.id]);
      },
      error: (e: HttpErrorResponse) => {
        this.working.set(false);
        this.fail(e, 'Die Rechnung konnte nicht erstellt werden.');
      },
    });
  }

  /** Eingaben verwerfen, Formular auf den gespeicherten Stand zurücksetzen. */
  cancelEdit() {
    const d = this.doc();
    if (d) this.apply(d);
    else {
      this.form.reset(undefined, { emitEvent: false });
      this.lines.clear({ emitEvent: false });
      this.addLine();
      this.customer.set(null);
      this.form.markAsPristine();
    }
    this.formSubmitted.set(false);
    this.message.set(null);
  }

  // ---------- Aktionen am Beleg ----------

  async finalize() {
    if (!this.id) return;
    const ok = await this.confirm.ask({
      title: `${this.typeInfo()?.label ?? 'Beleg'} festschreiben`,
      message:
        'Der Beleg erhält jetzt seine Nummer und kann danach nicht mehr geändert oder gelöscht werden.\n' +
        'Korrekturen sind nur noch über eine Stornierung möglich.',
      confirmLabel: 'Festschreiben',
    });
    if (!ok) return;

    const run = () => {
      this.working.set(true);
      this.api.finalize(this.id!, { accept_partial_advance: this.acceptPartial(), without_trip_values: this.skipTrips() }).subscribe({
        next: (d) => {
          this.working.set(false);
          this.apply(d);
          this.notify(true, `Festgeschrieben als ${d.number}.`);
        },
        error: (e: HttpErrorResponse) => {
          this.working.set(false);
          this.fail(e, 'Festschreiben fehlgeschlagen.');
          if (e.error?.errors?.advance || e.error?.errors?.trips) this.refreshAdvances();
        },
      });
    };
    // Ungespeicherte Änderungen werden zuerst gespeichert, damit der Beleg so festgeschrieben wird, wie er auf dem Schirm steht.
    if (this.form.dirty) this.save(run);
    else run();
  }

  async deleteDraft() {
    if (!this.id) return;
    const ok = await this.confirm.ask({
      title: 'Entwurf löschen',
      message: 'Der Entwurf wird gelöscht. Es ist noch keine Nummer vergeben, daran entsteht keine Lücke.',
      confirmLabel: 'Löschen',
      danger: true,
    });
    const id = this.id;
    if (ok) {
      this.api.remove(id).subscribe({
        next: () => {
          this.memory.forget('belege', id);
          this.form.markAsPristine();
          this.router.navigate(['/belege']);
        },
        error: (e) => this.fail(e, 'Löschen fehlgeschlagen.'),
      });
    }
  }

  async cancelDocument() {
    if (!this.id) return;
    const d = this.doc();
    const ok = await this.confirm.ask({
      title: 'Beleg stornieren',
      message:
        `${d?.number} wird durch eine Stornorechnung mit negativen Beträgen ausgeglichen.\n` +
        'Der Beleg selbst bleibt unverändert erhalten. Das lässt sich nicht rückgängig machen.',
      confirmLabel: 'Stornieren',
      danger: true,
    });
    if (!ok) return;
    this.working.set(true);
    this.api.cancel(this.id).subscribe({
      next: (storno) => {
        this.working.set(false);
        this.router.navigate(['/belege', storno.id]);
      },
      error: (e: HttpErrorResponse) => {
        this.working.set(false);
        this.fail(e, 'Stornieren fehlgeschlagen.');
      },
    });
  }

  convertTo(type: DocumentTypeValue) {
    if (!this.id) return;
    this.working.set(true);
    this.api.convert(this.id, type).subscribe({
      next: (neu) => {
        this.working.set(false);
        this.router.navigate(['/belege', neu.id]);
      },
      error: (e: HttpErrorResponse) => {
        this.working.set(false);
        this.fail(e, 'Der Folgebeleg konnte nicht erstellt werden.');
      },
    });
  }

  /** Druckvorschau. Zeigt den gespeicherten Stand (bei ungespeicherten Änderungen erst speichern). */
  openPdf() {
    const d = this.doc();
    if (!this.id) return;
    this.printPreview.open({
      title: `${this.typeLabel(d?.type)} ${d?.number ?? '(Entwurf)'}`,
      filename: `${d?.number ?? 'Entwurf'}.pdf`,
      load: () => this.api.pdf(this.id!),
    });
  }

  /**
   * E-Rechnung (XRechnung-XML) herunterladen. Hat der Beleg noch keine, entsteht sie jetzt einmal (ältere Rechnung, Kunde erst
   * später auf E-Rechnung umgestellt). Fehlen dafür Angaben, nennt die Meldung sie.
   */
  downloadEInvoice() {
    this.downloadEInvoiceFile('xml');
  }

  /** ZUGFeRD-Fassung: das archivierte PDF mit eingebetteter XRechnung. */
  downloadZugferd() {
    this.downloadEInvoiceFile('zugferd');
  }

  private downloadEInvoiceFile(kind: 'xml' | 'zugferd') {
    const d = this.doc();
    if (!this.id || !d) return;
    this.working.set(true);
    (kind === 'xml' ? this.api.einvoice(this.id) : this.api.zugferd(this.id)).subscribe({
      next: (blob) => {
        this.working.set(false);
        const url = URL.createObjectURL(blob);
        const a = document.createElement('a');
        a.href = url;
        a.download = `${d.number ?? 'e-rechnung'}${kind === 'xml' ? '.xml' : '-zugferd.pdf'}`;
        a.click();
        URL.revokeObjectURL(url);
        this.refreshPayment();   // holt auch das Kennzeichen „E-Rechnung“ des Belegs
      },
      error: async (e: HttpErrorResponse) => {
        this.working.set(false);
        this.fail(await this.readBlobError(e), 'Die E-Rechnung konnte nicht erzeugt werden.');
      },
    });
  }

  /** Eine Fehlerantwort, die als Blob ankam (weil die Anfrage eine Datei erwartete), wieder in ihr JSON verwandeln. */
  private async readBlobError(err: HttpErrorResponse): Promise<HttpErrorResponse> {
    if (err.error instanceof Blob) {
      try {
        return new HttpErrorResponse({ error: JSON.parse(await err.error.text()), status: err.status, statusText: err.statusText });
      } catch {
        return err;
      }
    }
    return err;
  }

  typeLabel(value: string | null | undefined): string {
    return this.types().find((t) => t.value === value)?.label ?? value ?? '';
  }

  // ---------- Meldungen ----------

  private fail(err: HttpErrorResponse, fallback: string) {
    // Festschreiben und Storno melden jede fehlende Angabe einzeln (errors.document).
    let list = (err.error?.errors?.document as string[] | undefined) ?? [];
    // Was zur Anzahlung gehört, steht schon im Kasten „Anzahlung klären“ und wird hier nicht wiederholt.
    const advance = (err.error?.errors?.advance as string[] | undefined) ?? [];
    if (advance.length) list = ['Noch nicht festgeschrieben: Bitte zuerst die Anzahlung klären.', ...list.filter((m) => !advance.includes(m))];
    const trips = (err.error?.errors?.trips as string[] | undefined) ?? [];
    if (trips.length) list = [...list.filter((m) => !trips.includes(m)), 'Noch nicht festgeschrieben: Bitte zuerst die Fahrt erfassen.'];
    const first = Object.values(fieldErrors(err))[0];
    if (list.length > 1) this.notify(false, 'Der Beleg ist noch nicht vollständig:', list);
    else this.notify(false, list[0] ?? (err.status === 422 ? (first ?? fallback) : httpErrorText(err, fallback)));
  }

  /** Meldung ganz oben zeigen UND dorthin scrollen (die Speicherleiste sitzt weit unten). */
  private notify(ok: boolean, text: string, list?: string[]) {
    this.message.set({ ok, text, list });
    this.host.nativeElement.scrollIntoView({ block: 'start', behavior: 'smooth' });
  }
}
