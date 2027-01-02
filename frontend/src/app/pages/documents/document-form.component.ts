import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, ElementRef, OnInit, computed, effect, inject, signal, viewChild } from '@angular/core';
import { AbstractControl, FormArray, FormBuilder, FormGroup, ReactiveFormsModule, Validators } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { NgbModal } from '@ng-bootstrap/ng-bootstrap';
import { CustomerLineComponent } from '../../shared/customer-line.component';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { EmptyDateDirective } from '../../shared/empty-date.directive';
import { BackNavigation } from '../../core/back-navigation.service';
import { AuthService } from '../../core/auth.service';
import { ConfirmService } from '../../core/confirm.service';
import { ListMemory } from '../../core/list-memory.service';
import { CustomerService } from '../../core/customer.service';
import { BusDocument, DocumentInput, DocumentService, DocumentTypeInfo, DocumentTypeValue, OpenOrder, TripSuggestion, TripKindValue, documentState, isWithoutTrip } from '../../core/document.service';
import { useFormPage } from '../../core/form-page';
import { saveBlob } from '../../core/file-download';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { JourneyService } from '../../core/journey.service';
import { PricingService, PricingSettings } from '../../core/pricing.service';
import { SettingsService, TaxRate } from '../../core/settings.service';
import { MailModalComponent } from '../../shared/mail-modal.component';
import { SentMailsComponent } from '../../shared/sent-mails.component';
import { PrintPreviewService } from '../../core/print-preview.service';
import { CustomerNameComponent } from '../../shared/customer-name.component';
import { HelpLinkComponent } from '../../help/help-link.component';
import { LineStep, RouteLineComponent } from '../../shared/route-line.component';
import { CalcLine, deductionNote, formatAmount, formatCents, summarize } from './document-calc';
import { DayRateLine, DayRateSuggestion, suggestDayRate } from './day-rate-suggestion';
import { draftStep } from './document-next-action';
import { journeyLine } from '../journeys/journey-line';
import { Step, StepAction, journeyStep, paymentStep, sendStep } from '../journeys/journey-step';
import { DocumentContactsComponent } from './document-contacts.component';
import { DocumentPaymentsComponent } from './document-payments.component';
import { OrderRestartModalComponent } from './order-restart-modal.component';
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
/** Angebot und Auftrag brauchen auch die Rückkehr (wie auf dem Server, DocumentType::requiresReturnDate) */
const needsReturnDate = (type: unknown): boolean => ['angebot', 'auftragsbestaetigung'].includes(String(type));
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
  imports: [FormErrorsDirective, DatePipe, ReactiveFormsModule, RouterLink, CustomerNameComponent, HelpLinkComponent, DocumentPaymentsComponent, DocumentContactsComponent, RouteLineComponent, EmptyDateDirective, DocumentSheetComponent, SentMailsComponent, CustomerLineComponent],
  templateUrl: './document-form.component.html',
  host: { class: 'form-page form-page-record' },
})
export class DocumentFormComponent implements OnInit {
  private host = inject<ElementRef<HTMLElement>>(ElementRef);
  private api = inject(DocumentService);
  private journeys = inject(JourneyService);
  private customers = inject(CustomerService);
  private settings = inject(SettingsService);
  private pricingApi = inject(PricingService);
  private fb = inject(FormBuilder);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private backNav = inject(BackNavigation);
  private auth = inject(AuthService);
  private confirm = inject(ConfirmService);
  private modals = inject(NgbModal);
  private memory = inject(ListMemory);
  private printPreview = inject(PrintPreviewService);

  /** Festschreiben: Rechnungen nur Administrator und Buchhaltung, Angebot und Auftragsbestätigung auch der Disponent (der Server prüft zusätzlich). */
  canFinalize = computed(() => this.canBook() || (this.canPlan() && ['angebot', 'auftragsbestaetigung'].includes(this.doc()?.type ?? '')));
  /** Stornieren und Zahlungen buchen */
  canBook = computed(() => ['admin', 'buchhaltung'].includes(this.auth.user()?.role ?? ''));
  /** Die Streckenplanung sehen nur Administrator und Disponent: Nur ihnen zeigt das neue Angebot den Hinweis darauf. */
  canPlan = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  id: string | null = null;
  doc = signal<BusDocument | null>(null);
  types = signal<DocumentTypeInfo[]>([]);
  taxRates = signal<TaxRate[]>([]);
  /** Preiseinstellungen: liefern die Fahrtarten und den Steuersatz je Fahrtart. Fehlen sie (kein Recht, Fehler), bleibt der Satz Handarbeit. */
  pricing = signal<PricingSettings | null>(null);
  vehicleTypes = computed(() => this.pricing()?.vehicle_types ?? []);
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
  /** Die Suche ist fertig und hat nichts gefunden */
  customerNothing = signal(false);
  private customerTimer?: ReturnType<typeof setTimeout>;

  readonly formatCents = formatCents;
  /** Betrag mit umgekehrtem Vorzeichen: Ein Abzug von 357 € steht als „−357,00 €“, bei einem Storno (negativ) als positiver Betrag. */
  minus = (v: string) => formatCents(-Math.round(Number(v) * 100));
  readonly amount = formatAmount;
  readonly deductionNote = deductionNote;

  form = this.fb.nonNullable.group({
    // Von Hand entsteht nur eine Rechnung ohne Fahrt; Angebot und Auftrag beginnen mit „Neue Fahrt“ oder auf der Reise
    type: ['rechnung' as DocumentTypeValue, Validators.required],
    customer_id: ['' as string, Validators.required],
    subject: [''],
    document_date: [''],
    // Pflicht je nach Belegart (wie auf dem Server, DocumentType::requiresServiceDate)
    service_date_from: ['', (c: AbstractControl) => (needsServiceDate(c.parent?.get('type')?.value) && !c.value ? { required: true } : null)],
    service_date_to: ['', (c: AbstractControl) => {
      if (!needsReturnDate(c.parent?.get('type')?.value)) return null;
      return !c.value ? { required: true } : c.value < c.parent?.get('service_date_from')?.value ? { order: true } : null;
    }],
    pickup_place: [''],
    destination: [''],
    one_way: [false],
    abroad: [false],
    vehicle_type: [''],
    buses: [1],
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

  // ---------- Rückerfassung ----------
  tripCheck = computed(() => this.doc()?.trip_check ?? null);
  /** Fahrten dieser Rechnung, die noch nicht rückerfasst sind. Festschreiben geht trotzdem, aber erst nach einer Rückfrage. */
  openTrips = computed(() => (this.readonly() ? [] : (this.tripCheck()?.open_orders ?? [])));
  /** Rückerfasst, steht aber nicht (mehr) in der Rechnung, etwa weil jemand die Position gelöscht hat */
  openSuggestions = computed(() => (this.readonly() ? [] : (this.tripCheck()?.suggestions ?? [])));
  /** Alle offenen Fahrten kommen erst noch: der Tag, ab dem die erste sich erfassen lässt */
  tripsFrom = computed(() => {
    const days = (this.tripCheck()?.open_orders ?? []).map((o) => o.report_from ?? '');
    return days.length && days.every(Boolean) ? days.sort()[0] : null;
  });

  /** Lässt sich ohne weitere Eingabe übernehmen: Betrag oder Kilometer stehen fest */
  private complete(s: TripSuggestion): boolean {
    return s.takeable && (s.kind === 'abroad' ? Number(s.quantity) > 0 : s.kind === 'km' || s.net !== null);
  }

  /** Was fehlt, wieder in die Rechnung, eins nach dem anderen */
  takeAll() {
    const next = () => {
      const s = this.openSuggestions().find((x) => this.complete(x));
      if (!s) {
        this.working.set(false);
        const left = this.openSuggestions();
        this.notify(!left.length, left.length
          ? `Das ließ sich nicht übernehmen: ${left.map((x) => x.title).join(', ')}. Bitte tragen Sie es als Position ein.`
          : 'Übernommen. Prüfen Sie die Positionen und den neuen Betrag, dann schreiben Sie die Rechnung fest.');
        return;
      }
      this.working.set(true);
      this.api.takeTripLine(this.id!, s.ref, s.kind === 'abroad' ? { km: Number(s.quantity) } : {}).subscribe({
        next: (d) => { this.apply(d); next(); },
        error: (e: HttpErrorResponse) => { this.working.set(false); this.fail(e, 'Übernehmen fehlgeschlagen.'); },
      });
    };
    if (this.form.dirty) this.save(next);
    else next();
  }

  openReport(orderId: string, status?: string) {
    // Ohne Bus und Fahrer gibt es noch keine Rückerfassung
    void this.router.navigate(status === 'entwurf' ? ['/fahrtauftraege', orderId] : ['/fahrtauftraege', orderId, 'rueckerfassung']);
  }

  /** Neue Rechnung: Aufträge des gewählten Kunden, aus denen sie besser entsteht */
  openOrders = signal<OpenOrder[]>([]);

  readonly = computed(() => this.doc()?.status === 'festgeschrieben');
  cancelled = computed(() => !!this.doc()?.cancelled_by_id);
  /** Eine neuere Fassung gilt: Hier geht es nicht mehr weiter. */
  replaced = computed(() => !!this.doc()?.replaced_by);
  readonly documentState = documentState;
  typeInfo = computed(() => this.types().find((t) => t.value === (this.doc()?.type ?? this.form.controls.type.value)));
  canCancel = computed(() => {
    const d = this.doc();
    // Eine abgezogene Anzahlung lässt sich erst nach dem Storno der Rechnung stornieren
    return !!d && this.readonly() && !this.cancelled() && !!this.typeInfo()?.invoice && d.type !== 'gutschrift' && !d.payment?.settled_by && this.canBook();
  });
  /** Aktionen der rechten Spalte an einem festgeschriebenen Beleg: E-Rechnung und Stornieren */
  sideActions = computed(() => this.readonly());
  journeyCancelled = computed(() => this.doc()?.journey?.state === 'abgesagt');
  /** Belege der Planung (nicht Rechnung und Storno): Bei einer abgesagten Reise gesperrt, der Server prüft es ebenfalls. */
  blockedByCancellation = computed(() => this.journeyCancelled() && ['angebot', 'auftragsbestaetigung', 'anzahlung'].includes(this.doc()?.type ?? ''));
  /** Folgebelege, die es noch nicht gibt und die nicht schon der nächste Schritt sind (vor allem die freiwillige Anzahlung) */
  followUpTypes(): DocumentTypeValue[] {
    const d = this.doc();
    if (!d || !this.readonly() || this.cancelled() || this.replaced() || this.journeyCancelled()) return [];
    const next = this.step()?.action?.kind;
    // Eine neue Fassung dieses Belegs ist schon als Entwurf da: Folgebelege entstehen erst aus ihr
    if (d.journey?.documents.some((x) => x.type === d.type && x.status === 'entwurf' && !x.cancelled)) return [];
    const existing = d.existing_followups ?? {};
    // Die Fahrt ist rückerfasst, jetzt kommt die Rechnung: Eine Anzahlung ergibt keinen Sinn mehr
    const trips = d.journey?.trip_order_list.filter((t) => !t.cancelled_at) ?? [];
    const driven = trips.length > 0 && trips.every((t) => t.status === 'erledigt');
    return (this.typeInfo()?.convertible_to ?? []).filter((t) => !existing[t]
      && !(t === 'auftragsbestaetigung' && next === 'order') && !(t === 'rechnung' && next === 'invoice')
      // Nach der festgeschriebenen Rechnung gibt es keine neue Anzahlung mehr: Sie würde nie abgezogen.
      && !(t === 'anzahlung' && (driven || existing['rechnung']?.status === 'festgeschrieben')));
  }

  /** Warum es zu diesem Angebot keine Kontakte mehr gibt: ersetzt, oder der Kunde hat längst zugesagt */
  contactsClosed(): string | null {
    if (this.replaced()) return 'Ein neueres Angebot hat dieses ersetzt. Neue Kontakte tragen Sie dort ein.';
    const order = this.doc()?.journey?.documents.some((x) => x.type === 'auftragsbestaetigung' && x.status === 'festgeschrieben' && !x.cancelled);
    return order ? 'Der Auftrag ist bestätigt, Nachfassen ist nicht mehr nötig.' : null;
  }

  /** Angebot oder Auftrag noch ohne Preis („Neue Fahrt“ erlaubt das beim Angebot): So lässt er sich nicht festschreiben. */
  private noPrice(): boolean {
    const d = this.doc();
    return !!d && ['angebot', 'auftragsbestaetigung'].includes(d.type) && !!d.lines?.length && d.lines.every((l) => Number(l.unit_price) === 0);
  }

  /** „Festschreiben“ oben rechts: solange es nicht schon als nächster Schritt im Kasten steht */
  finalizeInHead(): boolean {
    if (this.readonly() || !this.canFinalize() || this.blockedByCancellation()) return false;
    if (this.noPrice()) return false;
    if (!this.line().length) return true;
    return !!this.step() && this.step()!.action?.kind !== 'finalize' && !this.form.dirty && !this.advanceBlocks() && !!this.doc()?.customer_id;
  }

  /** „Angebot bearbeiten“ oder „Stornieren und neu“: nur am geltenden Beleg, und nur, wenn es nicht schon der nächste Schritt ist */
  reviseLabel(): string | null {
    const d = this.doc();
    const q = d?.journey?.quote;
    if (!d || !q || q.issued_id !== d.id || !this.canPlan() || this.step()?.action?.kind === 'quote') return null;
    return q.action === 'new_offer' ? 'Angebot bearbeiten' : q.action === 'restart' ? 'Stornieren und neu' : null;
  }

  /** Nächster Schritt: im Entwurf dieser Beleg, danach derselbe wie auf der Reise, ohne Reise die Zahlung. */
  step(): Step | null {
    const d = this.doc();
    if (!d || this.cancelled() || d.type === 'gutschrift' && !d.journey) return null;
    if (d.status === 'entwurf') {
      if (this.blockedByCancellation()) return null;
      const dirty = this.form.dirty;
      const hasCustomer = !!this.form.getRawValue().customer_id;
      if (hasCustomer && !dirty) {
        if (this.advanceBlocks()) return { text: 'Klären Sie zuerst die Anzahlung (Kasten „Anzahlung klären“ darunter).' };
        const from = this.tripsFrom();
        if (from) return { text: `Die Fahrt ist erst am ${from.split('-').reverse().join('.')}. Erfassen Sie sie danach, dann schreiben Sie die Rechnung fest.` };
        const trip = this.openTrips().find((o) => !o.report_from);
        if (trip) {
          const plan = trip.status === 'entwurf';
          return { text: plan ? 'Die Fahrt ist noch nicht rückerfasst. Dafür fehlen im Fahrtauftrag noch Angaben.' : 'Die Fahrt ist noch nicht rückerfasst. Erfassen Sie sie zuerst, dann kommen Zusatzleistungen und Kosten von unterwegs in die Rechnung.',
            action: { kind: 'link', label: plan ? 'Fahrtauftrag öffnen' : 'Fahrt rückerfassen', icon: plan ? 'bi-bus-front' : 'bi-clipboard-check', link: ['/fahrtauftraege', trip.id, ...(plan ? [] : ['rueckerfassung'])] } };
        }
        // Ohne gefahrene Kilometer oder Auslandsanteil lässt sich nicht festschreiben. Eine gelöschte Leistung dagegen ist entschieden
        const open = this.openSuggestions().filter((s) => this.tripCheck()?.required && (s.kind === 'km' || s.kind === 'abroad') && this.complete(s));
        if (open.length) {
          return { text: `In der Rechnung fehlt noch: ${open.map((s) => s.title).join(', ')}.`, action: { kind: 'take', label: 'In die Rechnung übernehmen', icon: 'bi-box-arrow-in-down' } };
        }
      }
      const q = d.journey?.quote;
      const outdated = q?.draft_id === d.id && q.pending > 0 && this.canPlan();
      return draftStep({ type: d.type, dirty, hasCustomer, canFinalize: this.canFinalize(), outdatedJourney: outdated ? d.journey!.id : null, noPrice: this.noPrice(), restarted: !!d.restarts });
    }
    // Diese Rechnung ist noch nicht verschickt: Das Häkchen steht rechts im Kasten
    if (!d.sent_at && (d.payment?.state === 'offen' || d.payment?.state === 'teilweise')) return sendStep({ id: d.id, type: d.type, number: d.number }, true);
    if (d.journey) return journeyStep(d.journey, { plan: this.canPlan(), book: this.canBook() });
    return paymentStep({ id: d.id, type: d.type, number: d.number, payment_state: d.payment?.state ?? null }, this.canBook());
  }

  doStep(a: StepAction) {
    switch (a.kind) {
      case 'save': return this.save();
      case 'finalize': return void this.finalize();
      case 'take': return this.takeAll();
      case 'send': return void this.sendMail();
      case 'quote': return void this.revise();
      case 'order': return this.convertTo('auftragsbestaetigung', a.documentId);
      case 'invoice': return this.convertTo('rechnung', a.documentId);
      case 'link':
        if (a.link![0] !== '/belege') return void this.router.navigate(a.link!, { queryParams: a.queryParams });
        return a.link![1] === this.id ? this.startPayment() : void this.openDocument(a.link![1], null, a.fragment);
      default: {
        const field = document.getElementById(a.kind === 'price' ? 'price0' : 'customerSearch');
        field?.focus({ preventScroll: true });
        field?.scrollIntoView({ behavior: 'smooth', block: 'center' });
      }
    }
  }

  /** Angebot bearbeiten: Bis es festgeschrieben ist, gilt das alte weiter. Ein zugesagter Auftrag wird dagegen storniert und neu angelegt. */
  async revise() {
    const j = this.doc()?.journey;
    if (!j || this.working()) return;
    if (j.quote.action === 'restart') {
      const id = await OrderRestartModalComponent.ask(this.modals, this.id!, j);
      if (id) void this.router.navigate(['/belege', id]);
      return;
    }
    const ok = await this.confirm.ask({
      title: 'Angebot bearbeiten',
      message: 'Sie bearbeiten eine Kopie als Entwurf, geänderte Strecken werden neu gerechnet. Das bisherige Angebot gilt weiter, bis Sie die Kopie festschreiben. Sie bekommt dann eine eigene Nummer.',
      confirmLabel: 'Bearbeiten',
    });
    if (!ok) return;
    this.working.set(true);
    this.journeys.quote(j.id).subscribe({
      next: (r) => {
        this.working.set(false);
        void this.router.navigate(['/belege', r.id]);
      },
      error: (e: HttpErrorResponse) => {
        this.working.set(false);
        this.fail(e, 'Der Entwurf zum Bearbeiten konnte nicht erstellt werden.');
      },
    });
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

  /** Die Haltestellen der Reise; eine Rechnung ohne Reise hat nur sich selbst und die Zahlung. */
  line = computed<LineStep[]>(() => {
    const d = this.doc();
    if (!d) return [];
    if (d.journey) return journeyLine(d.journey);
    if (d.type !== 'rechnung' || this.cancelled()) return [];
    const final = d.status === 'festgeschrieben';
    return [{ label: 'Rechnung', state: final ? 'done' : 'current' }, { label: 'Bezahlt', state: !final ? 'open' : d.payment?.state === 'bezahlt' ? 'done' : 'current' }];
  });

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
  typeValue = signal<DocumentTypeValue>('rechnung');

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

    // Eine Tagesfahrt ist der Normalfall: Die Rückkehr folgt der Abreise, bis sie später liegt
    this.form.controls.service_date_from.valueChanges.subscribe((from) => {
      const to = this.form.controls.service_date_to;
      // Rechnung ohne Fahrt: Es gibt nur „Leistung am“, das Ende ist derselbe Tag
      if (this.withoutTrip()) to.setValue(from);
      else if (from && this.returnRequired() && (!to.value || to.value < from)) to.setValue(from);
      else to.updateValueAndValidity({ emitEvent: false });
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
    this.errors.set({});
    this.datesTouched.set(false);
    this.acceptPartial.set(false);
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
    this.customer.set(d.customer ?? null);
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
        pickup_place: d.by_hand?.pickup_place ?? '',
        destination: d.by_hand?.destination ?? '',
        one_way: d.by_hand?.one_way ?? false,
        abroad: d.by_hand?.abroad ?? false,
        vehicle_type: d.by_hand?.vehicle_type ?? '',
        buses: d.by_hand?.buses ?? 1,
        payment_term_days: d.payment_term_days,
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
      // Reise aus einzelnen Fahrten: Die Tage folgen den Fahrten und lassen sich nur dort ändern
      if (d.collection) for (const date of [this.form.controls.service_date_from, this.form.controls.service_date_to]) date.disable({ emitEvent: false });
    }
    this.form.markAsPristine();
    this.tick.update((n) => n + 1);
  }

  /** Häkchen „An den Kunden verschickt“: an jedem festgeschriebenen Beleg; gilt er nicht mehr, nur noch, wenn es gesetzt ist */
  showSent = computed(() => this.readonly() && (!(this.cancelled() || this.replaced()) || !!this.doc()?.sent_at));

  /** „Per E-Mail senden …“ oben rechts, außer es ist gerade der nächste Schritt */
  mailInHead(): boolean {
    return this.readonly() && !this.cancelled() && !this.replaced() && this.step()?.action?.kind !== 'send';
  }

  async sendMail() {
    const d = this.doc()!;
    const r = await MailModalComponent.ask(this.modals, { kind: 'documents', id: d.id }, `${this.typeLabel(d.type)} ${d.number}`);
    if (!r || this.id !== d.id) return;
    this.notify(true, r.text);
    this.contactsVersion.update((n) => n + 1); // Ein Angebot trägt den Kontakt von selbst ein
    this.refreshSent();
  }

  contactsVersion = signal(0);

  private refreshSent() {
    const id = this.id!;
    this.api.get(id).subscribe((d) => this.doc.update((cur) => (cur?.id === id ? { ...cur, sent_at: d.sent_at, sent_by_name: d.sent_by_name, mails: d.mails, journey: d.journey } : cur)));
  }

  setSent(e: Event) {
    const box = e.target as HTMLInputElement;
    this.working.set(true);
    this.message.set(null);
    this.api.setSent(this.id!, box.checked).subscribe({
      next: (d) => {
        this.working.set(false);
        this.doc.update((cur) => (cur ? { ...cur, sent_at: d.sent_at, sent_by_name: d.sent_by_name, journey: d.journey } : cur));
      },
      error: (err: HttpErrorResponse) => {
        this.working.set(false);
        box.checked = !!this.doc()?.sent_at;
        this.fail(err, 'Das Häkchen konnte nicht gespeichert werden.');
      },
    });
  }

  /** Nach einer Zahlungsbuchung: Zahlstand des Belegs neu holen (nur dieser Teil, das Formular bleibt unberührt). */
  refreshPayment() {
    const id = this.id;
    if (!id) return;
    this.api.get(id).subscribe((d) => this.doc.update((cur) => (cur ? { ...cur, payment: d.payment, journey: d.journey, existing_followups: d.existing_followups, einvoice_format: d.einvoice_format, mail_format: d.mail_format } : cur)));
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
    this.customerNothing.set(false);
    clearTimeout(this.customerTimer);
    if (q.trim().length < 2) {
      this.customerHits.set([]);
      return;
    }
    this.customerTimer = setTimeout(() => {
      this.customers.list({ q: q.trim(), type: '', archived: false, page: 1, sort: 'name', dir: 'asc' }).subscribe((p) => {
        // Eine ältere Antwort darf eine neuere Eingabe nicht überschreiben
        if (q !== this.customerQuery()) return;
        this.customerNothing.set(!p.data.length);
        this.customerHits.set(p.data.slice(0, 8).map((c) => ({
          id: c.id, display_name: c.display_name, customer_number: c.customer_number, company_name: c.company_name,
          first_name: c.first_name, last_name: c.last_name, postal_code: c.postal_code, city: c.city,
        })));
      });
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

  /** Rechnung ohne Fahrt (zum Beispiel eine Stornogebühr): ein Datum „Leistung am“ statt Abreise und Rückkehr */
  withoutTrip(): boolean {
    const d = this.doc();
    return d ? d.type === 'rechnung' && isWithoutTrip(d) : this.typeValue() === 'rechnung';
  }

  returnRequired(): boolean {
    return needsReturnDate(this.doc()?.type ?? this.typeValue());
  }

  /** Ein Angebot oder Auftrag ohne geplante Strecke: Bereitstellungsort und Ziel stehen dann hier. */
  byHand(): boolean {
    const d = this.doc();
    return d ? !!d.by_hand : this.returnRequired();
  }

  /** Fahrt mit Festpreis: Umfang, Fahrzeugtyp und Zahl der Busse gehören zur Vereinbarung und stehen auch hier. */
  fixedTrip(): boolean {
    return this.doc()?.by_hand?.buses !== undefined;
  }

  /** Fehler je Feld vom Server, am Feld rot (FormErrorsDirective) */
  errors = signal<Record<string, string>>({});

  invalid(name: 'customer_id' | 'service_date_from' | 'service_date_to'): boolean {
    return (this.formSubmitted() && this.form.controls[name].invalid) || !!this.errors()[name];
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
      service_date_to: empty(this.withoutTrip() ? v.service_date_from : v.service_date_to),
      ...(this.byHand() ? { pickup_place: empty(v.pickup_place.trim()), destination: empty(v.destination.trim()) } : {}),
      ...(this.fixedTrip() ? { one_way: v.one_way, abroad: v.abroad, vehicle_type: v.vehicle_type, buses: Number(v.buses) } : {}),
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
    // Vor der Prüfung: So springt auch ein zweiter Versuch wieder zum ersten roten Feld
    this.errors.set({});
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
    this.errors.set({});
    this.message.set(null);
  }

  // ---------- Aktionen am Beleg ----------

  async finalize() {
    if (!this.id) return;
    // Fehlt eine Pflichtangabe: gleich rot am Feld, nicht erst nach der Rückfrage
    if (this.form.invalid) {
      this.save();
      return;
    }
    const type = this.doc()?.type;
    const withoutTrips = await this.decideTrips();
    if (withoutTrips === null) return;
    // Wer sich gerade entschieden hat, hat auch die Folgen schon gelesen
    const ok = withoutTrips || await this.confirm.ask({
      title: `${this.typeInfo()?.label ?? 'Beleg'} festschreiben`,
      message:
        'Der Beleg erhält jetzt seine Nummer und kann danach nicht mehr geändert oder gelöscht werden.\n' +
        `${this.doc()?.customer?.einvoice && this.typeInfo()?.invoice ? 'PDF und E-Rechnung werden' : 'Das PDF wird'} dabei von selbst erstellt und gespeichert. Verschickt wird noch nichts, das machen Sie danach mit „Per E-Mail senden“.\n` +
        (type === 'auftragsbestaetigung'
          ? `Die Fahrtaufträge entstehen, je ${this.doc()?.collection ? 'Fahrt und Bus' : 'Bus'} einer. Der Auftrag ist damit fest; ändert sich später etwas, gibt es „Stornieren und neu“.`
          : type === 'angebot' ? 'Ändert sich später etwas, gibt es „Angebot bearbeiten“.' : 'Korrekturen sind nur noch über eine Stornierung möglich.'),
      confirmLabel: 'Festschreiben',
    });
    if (!ok) return;

    const run = () => {
      this.working.set(true);
      this.api.finalize(this.id!, this.doc()!.type, { accept_partial_advance: this.acceptPartial(), without_trip_values: withoutTrips }).subscribe({
        next: (d) => {
          this.working.set(false);
          this.apply(d);
          const files = !this.typeInfo()?.invoice ? '' : d.einvoice_format
            ? ' PDF und E-Rechnung sind erstellt und gespeichert. Bitte schicken Sie die Rechnung jetzt dem Kunden.'
            : ' Das PDF ist erstellt und gespeichert. Bitte schicken Sie die Rechnung jetzt dem Kunden.';
          this.notify(true, `Festgeschrieben als ${d.number}.${files}`);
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

  /**
   * Vor dem Festschreiben einer Rechnung: Ist die Fahrt nicht rückerfasst oder fehlt etwas daraus, entscheidet der Benutzer.
   * false: nichts offen; true: ausdrücklich ohne diese Angaben festschreiben; null: jetzt nicht festschreiben.
   */
  private async decideTrips(): Promise<boolean | null> {
    const final = 'Nach dem Festschreiben lässt sich das nicht mehr ergänzen, nur noch mit Storno und neuer Rechnung.';
    const alt = 'Ohne diese Angaben festschreiben';
    const open = this.openSuggestions();
    const required = !!this.tripCheck()?.required;
    const byRoute = !!this.tripCheck()?.by_route;
    const trips = this.openTrips();
    // Nach Strecke oder ins Ausland: Der Server verlangt die Rückerfassung, hier gibt es nichts zu entscheiden
    if (required && trips.length) {
      const from = this.tripsFrom();
      const trip = trips.find((o) => !o.report_from);
      const go = await this.confirm.ask({ title: byRoute ? 'Die Fahrt ist noch nicht rückerfasst' : 'Die Fahrt ins Ausland ist noch nicht rückerfasst', cancelLabel: trip ? 'Abbrechen' : 'Schließen',
        message: `${byRoute ? 'Abgerechnet wird nach gefahrenen Kilometern, sie fehlen noch.' : 'Ohne die Rückerfassung fehlt der Auslandsanteil für die Umsatzsteuer.'}${from ? ` Die Fahrt ist erst am ${from.split('-').reverse().join('.')}.` : ''}`,
        confirmLabel: trip ? (trip.status === 'entwurf' ? 'Fahrtauftrag öffnen' : 'Erst Fahrt rückerfassen') : 'Noch warten' });
      if (go && trip) this.openReport(trip.id, trip.status);
      return null;
    }
    const km = byRoute && open.some((s) => s.kind === 'km');
    if (km || (required && open.some((s) => s.kind === 'abroad'))) {
      if (await this.confirm.ask({ title: `${km ? 'Die gefahrenen Kilometer fehlen' : 'Der Auslandsanteil fehlt'} noch in der Rechnung`, message: `Rückerfasst, aber noch nicht in der Rechnung:\n${open.map((s) => `• ${s.title}`).join('\n')}`, confirmLabel: 'In die Rechnung übernehmen' })) this.takeAll();
      return null;
    }
    if (open.length) {
      const way = await this.confirm.choose({ title: 'Das steht nicht in der Rechnung',
        message: `Bei der Fahrt erfasst, aber nicht in der Rechnung:\n${open.map((s) => `• ${s.title}${s.net !== null ? `, ${this.amount(s.net)} netto` : ''}`).join('\n')}\n\n${final}`,
        confirmLabel: 'In die Rechnung übernehmen', altLabel: alt });
      if (way === 'main') this.takeAll();
      if (way !== 'alt') return null;
    }
    if (trips.length) {
      const lost = 'Zusatzleistungen und Kosten von unterwegs können in dieser Rechnung nicht berücksichtigt werden, ebenso wenig Kilometer im Ausland, für die keine deutsche Umsatzsteuer anfällt.\n\n' + final;
      const from = this.tripsFrom();
      if (from) {
        return (await this.confirm.ask({ title: 'Die Fahrt hat noch nicht stattgefunden', confirmLabel: 'Trotzdem festschreiben', cancelLabel: 'Noch warten',
          message: `Die Fahrt ist erst am ${from.split('-').reverse().join('.')}. ${lost}` })) || null;
      }
      const trip = trips.find((o) => !o.report_from)!;
      const way = await this.confirm.choose({ title: trips.length > 1 ? `${trips.length} Fahrten sind noch nicht rückerfasst` : 'Die Fahrt ist noch nicht rückerfasst',
        message: lost, confirmLabel: trip.status === 'entwurf' ? 'Fahrtauftrag öffnen' : 'Erst Fahrt rückerfassen', altLabel: alt });
      if (way === 'main') this.openReport(trip.id, trip.status);
      return way === 'alt' ? true : null;
    }
    return open.length > 0;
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

  convertTo(type: DocumentTypeValue, from = this.id) {
    if (!from) return;
    this.working.set(true);
    this.api.convert(from, type).subscribe({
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

  /** Was rechts gerade läuft (die Taste zeigt es) und was zuletzt fertig wurde */
  preparing = signal<'create' | 'pdf' | 'xml' | 'zugferd' | null>(null);
  done = signal<string | null>(null);

  /**
   * E-Rechnung nachträglich erstellen (Kunde beim Festschreiben noch nicht auf E-Rechnung gestellt). Auf den PC kommt dabei nichts:
   * Senden und Herunterladen sind eigene Tasten. Fehlen Angaben, nennt die Meldung sie.
   */
  createEInvoice() {
    if (!this.id) return;
    this.begin('create');
    this.api.createEInvoice(this.id).subscribe({
      next: (d) => {
        this.end();
        this.doc.update((cur) => (cur ? { ...cur, einvoice_format: d.einvoice_format, mail_format: d.mail_format } : cur));
        this.done.set('Die E-Rechnung ist erstellt und gespeichert.');
      },
      error: (e: HttpErrorResponse) => {
        this.end();
        this.fail(e, 'Die E-Rechnung konnte nicht erstellt werden.');
      },
    });
  }

  /** Rechnung auf den PC holen: normaler Download des Browsers, ohne Ordnerzugriff (siehe FolderAccess). */
  download(kind: 'pdf' | 'xml' | 'zugferd') {
    const d = this.doc();
    if (!this.id || !d) return;
    this.begin(kind);
    const file = kind === 'pdf' ? this.api.pdf(this.id) : kind === 'xml' ? this.api.einvoice(this.id) : this.api.zugferd(this.id);
    file.subscribe({
      next: (blob) => {
        const name = d.number + (kind === 'pdf' ? '.pdf' : kind === 'xml' ? '.xml' : '-zugferd.pdf');
        saveBlob(blob, name);
        this.end();
        this.done.set(`${name} wurde heruntergeladen.`);
      },
      error: async (e: HttpErrorResponse) => {
        this.end();
        this.fail(await this.readBlobError(e), 'Die Datei konnte nicht geholt werden.');
      },
    });
  }

  private begin(what: 'create' | 'pdf' | 'xml' | 'zugferd') {
    this.working.set(true);
    this.preparing.set(what);
    this.done.set(null);
    this.message.set(null);
  }

  private end() {
    this.working.set(false);
    this.preparing.set(null);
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
    const errors = fieldErrors(err);
    // Beschreibung, Fahrtart und Steuerhinweis stehen in den Details: aufklappen, sonst sieht niemand das rote Feld
    for (const key of Object.keys(errors)) {
      const [, i] = key.match(/^lines\.(\d+)\.(?:description|trip_kind|tax_note)$/) ?? [];
      const line = i === undefined ? undefined : this.lines.at(+i);
      if (line) this.openLines.set(line as FormGroup, true);
    }
    this.errors.set(errors);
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
