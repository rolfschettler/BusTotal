import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { JourneyDetail, JourneyService, RideBody, RideWay } from '../../core/journey.service';
import { PricingService, PricingSettings } from '../../core/pricing.service';
import { CustomerLineComponent } from '../../shared/customer-line.component';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { HelpLinkComponent } from '../../help/help-link.component';

/**
 * Eine Fahrt zur Reise hinzufügen oder eine Fahrt mit Festpreis ändern. Fährt ein Bus den Ausflug, der auch hin und zurück fährt, gehört
 * der Ausflug zu dieser Fahrt und wird mit ihr abgerechnet. Kommt der Bus vom Betriebshof, ist es eine Fahrt wie jede andere (docs/fachlich/ablauf-fahrten.md, Abschnitt 4).
 */
@Component({
  selector: 'app-ride-form',
  imports: [FormErrorsDirective, FormsModule, HelpLinkComponent, RouterLink, CustomerLineComponent],
  templateUrl: './ride-form.component.html',
  host: { class: 'form-page form-page-record' },
})
export class RideFormComponent implements OnInit {
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private api = inject(JourneyService);
  private prices = inject(PricingService);

  readonly id = this.route.snapshot.paramMap.get('id')!;
  readonly sectionId = this.route.snapshot.paramMap.get('section');

  readonly ways: { value: RideWay; label: string }[] = [
    { value: 'hin_rueck', label: 'Hin und zurück' },
    { value: 'hin', label: 'Nur hin' },
    { value: 'rueck', label: 'Nur zurück' },
    { value: 'vor_ort', label: 'Ausflug vor Ort' },
  ];

  journey = signal<JourneyDetail | null>(null);
  blocked = signal<string | null>(null);
  way = signal<RideWay>('hin_rueck');
  pickup = signal('');
  destination = signal('');
  from = signal('');
  to = signal('');
  abroad = signal(false);
  chosen = signal<number[]>([]);
  newBuses = signal<number | null>(0);
  vehicleType = signal('reisebus');
  pricing = signal<'fest' | 'strecke' | null>(null);
  price = signal<number | null>(null);
  vehicleTypes = signal<PricingSettings['vehicle_types']>([]);

  errors = signal<Record<string, string>>({});
  error = signal<string | null>(null);
  saving = signal(false);
  placesTouched = false;
  toTouched = false;
  private done = false;
  private start = signal('');

  known = computed(() => this.journey()?.buses ?? []);
  busCount = computed(() => this.chosen().length + Number(this.newBuses() || 0));
  /** Ausflug: je Bus, wann er am Reiseziel steht; null: Er kommt vom Betriebshof. Ohne Tag gilt sein erster Aufenthalt (Regel im Server: RideService) */
  private stays = computed(() => {
    if (this.way() !== 'vor_ort') return [];
    const [from, to] = [this.from(), this.to() || this.from()];
    return [
      ...this.known().filter((b) => this.chosen().includes(b.no)).map((b) => b.stays
        .find((s) => s.id !== this.sectionId && (!from || (from >= s.date_from && (!s.date_to || to <= s.date_to)))) ?? null),
      ...(this.newBuses() ? [null] : []),
    ];
  });
  /** Die Hin- und Rückfahrt, mit der dieser Ausflug abgerechnet wird; null: Er hat eine eigene Abrechnung */
  home = computed(() => {
    const stays = this.stays();
    return stays.length && stays.every((s) => s?.home && s.pricing === stays[0]?.pricing) ? stays[0] : null;
  });
  /** Kein Ausflug vor Ort, sondern eine Fahrt wie jede andere */
  fromDepot = computed(() => this.stays().length > 0 && this.stays().every((s) => !s));
  byRoute = computed(() => (this.home()?.pricing ?? this.pricing()) === 'strecke');
  asksPrice = computed(() => !this.home() && this.pricing() === 'fest');
  wayHint = computed(() => ({
    hin_rueck: 'Ab Betriebshof und wieder zurück, ein Fahrtauftrag je Bus.',
    hin: 'Der Bus bringt die Gäste hin und fährt leer nach Hause.',
    rueck: 'Der Bus fährt leer zum Ziel und holt die Gäste ab.',
    vor_ort: 'Eine Fahrt am Reiseziel, zum Beispiel vom Hotel ins Museum und zurück.',
  })[this.way()]);

  private state = computed(() => JSON.stringify([this.way(), this.pickup(), this.destination(), this.from(), this.to(), this.abroad(), this.chosen(), this.newBuses(), this.vehicleType(), this.pricing(), this.price()]));
  dirty = computed(() => this.state() !== this.start());

  ngOnInit() {
    this.prices.get().subscribe((p) => this.vehicleTypes.set(p.vehicle_types));
    this.api.get(this.id).subscribe({
      next: (j) => {
        this.journey.set(j);
        if (j.quote.locked) this.blocked.set(j.quote.locked);
        else if (!j.collection) this.blocked.set('Das ist eine einzelne Fahrt, dazu gibt es keine weitere. Eine zusätzliche Fahrt legen Sie als neue Fahrt an.');
        else if (this.sectionId && j.sections.find((s) => s.id === this.sectionId)?.ride?.pricing !== 'fest') this.blocked.set('Diese Fahrt ändern Sie auf der Reise mit dem Stift.');
        this.reset();
      },
      error: (e: HttpErrorResponse) => this.blocked.set(httpErrorText(e, 'Die Reise konnte nicht geladen werden.')),
    });
  }

  /** Der Stand beim Öffnen: die gespeicherte Fahrt, sonst die Vorgaben für eine neue */
  reset() {
    const j = this.journey();
    const s = j?.sections.find((x) => x.id === this.sectionId);
    this.errors.set({});
    this.error.set(null);
    this.placesTouched = this.toTouched = !!s;
    this.vehicleType.set(j?.buses?.[0]?.type ?? 'reisebus');
    this.newBuses.set(j?.buses?.length ? 0 : 1);
    this.chosen.set(s?.ride?.bus_numbers ?? this.known().map((b) => b.no));
    this.pricing.set(s?.ride?.pricing ?? null);
    this.price.set(s?.ride?.price ?? null);
    this.abroad.set(s?.ride?.abroad ?? false);
    this.from.set(s?.start_on ?? '');
    this.to.set(s?.ride?.ends_on ?? '');
    if (s?.ride) {
      this.way.set(s.ride.way);
      this.pickup.set(s.pickup_place ?? '');
      this.destination.set(s.destination ?? '');
    } else {
      this.chooseWay(this.suggestedWay());
      // Reise an einem einzigen Tag: Auch die nächste Fahrt kann nur an ihm sein. Nach einer Hinfahrt steht das Ende der Reise noch nicht fest.
      const open = j?.sections.some((s) => s.ride?.way === 'hin') && !j.sections.some((s) => s.ride?.way === 'rueck');
      const day = !open && j?.date_from && j.date_from === (j.date_to ?? j.date_from) ? j.date_from : '';
      this.from.set(day);
      this.to.set(day);
    }
    this.start.set(this.state());
  }

  /** Nach der Hinfahrt fehlt meist die Rückfahrt, nach einer Hin- und Rückfahrt kommt ein Ausflug */
  private suggestedWay(): RideWay {
    const have = this.journey()?.sections.map((s) => s.ride?.way) ?? [];
    return !have.length ? 'hin_rueck' : have.includes('hin') && !have.includes('rueck') ? 'rueck' : 'vor_ort';
  }

  /** Orte vorschlagen, solange niemand eigene eingetragen hat */
  chooseWay(way: RideWay) {
    this.way.set(way);
    if (this.placesTouched) return;
    const main = this.journey()?.sections.find((s) => s.ride?.way === 'hin_rueck' || s.ride?.way === 'hin');
    const [from, to] = [main?.trip?.from ?? main?.pickup_place ?? '', main?.trip?.to ?? main?.destination ?? ''];
    this.pickup.set(way === 'vor_ort' || way === 'rueck' ? to : from);
    this.destination.set(way === 'rueck' ? from : '');
  }

  fromChanged(from: string) {
    this.from.set(from);
    if (from && (!this.toTouched || !this.to() || this.to() < from)) this.to.set(from);
  }

  toggleBus(no: number, on: boolean) {
    this.chosen.update((c) => (on ? [...c, no] : c.filter((x) => x !== no)).sort((a, b) => a - b));
    this.clear('bus_numbers');
  }

  choosePricing(p: 'fest' | 'strecke') {
    this.pricing.set(p);
    this.clear('billing');
    if (p === 'strecke') this.clear('price');
  }

  private clear(field: string) {
    this.errors.update(({ [field]: _gone, ...rest }) => rest);
    if (!Object.keys(this.errors()).length) this.error.set(null);
  }

  save() {
    if (this.saving() || !this.journey()) return;
    const extra = Number(this.newBuses() || 0);
    const errors: Record<string, string> = {
      ...(this.pickup().trim() ? {} : { pickup_place: 'Bitte den Abholort angeben.' }),
      ...(this.destination().trim() ? {} : { destination: 'Bitte das Ziel angeben.' }),
      ...(this.from() ? {} : { date_from: 'Bitte den ersten Tag angeben.' }),
      ...(!this.to() ? { date_to: 'Bitte den letzten Tag angeben.' } : this.from() && this.to() < this.from() ? { date_to: 'Der letzte Tag liegt vor dem ersten.' } : {}),
      ...(!Number.isInteger(extra) || extra < 0 || extra > 20 ? { new_buses: 'Bitte 0 bis 20 Busse angeben.' }
        : this.busCount() ? {} : this.known().length ? { bus_numbers: 'Bitte wählen, welcher Bus fährt.' } : { new_buses: 'Bitte mindestens einen Bus angeben.' }),
      ...(this.home() || this.pricing() ? {} : { billing: 'Bitte wählen, wie die Fahrt abgerechnet wird.' }),
      ...(this.asksPrice() && !(Number(this.price()) > 0) ? { price: 'Bitte den vereinbarten Preis angeben.' } : {}),
    };
    this.errors.set(errors);
    if (Object.keys(errors).length) {
      this.error.set('Bitte die markierten Felder korrigieren.');
      return;
    }
    const body: RideBody = {
      way: this.way(), pickup_place: this.pickup().trim(), destination: this.destination().trim(), date_from: this.from(), date_to: this.to(), abroad: this.abroad(),
      bus_numbers: this.chosen(), new_buses: extra, vehicle_type: extra ? this.vehicleType() : null,
      pricing: this.home() ? null : this.pricing(), price: this.asksPrice() ? this.price() : null,
    };
    this.error.set(null);
    this.saving.set(true);
    const call = this.sectionId ? this.api.updateRide(this.id, this.sectionId, body) : this.api.addRide(this.id, body);
    call.subscribe({
      next: (j) => {
        this.done = true;
        if (j.ride?.by_route) void this.router.navigate(['/streckenplanung'], { queryParams: { journey: this.id, section: j.ride.id } });
        else void this.router.navigate(['/reisen', this.id], { state: { rideSaved: true } });
      },
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.errors.set(fieldErrors(e));
        this.error.set(httpErrorText(e, 'Die Fahrt konnte nicht gespeichert werden.'));
      },
    });
  }

  canLeave = useFormPage({ unsaved: () => !this.done && !!this.journey() && !this.blocked() && this.dirty(), save: () => this.save() });

  back() {
    void this.router.navigate(['/reisen', this.id]);
  }
}
