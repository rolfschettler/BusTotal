import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { AuthService } from '../../core/auth.service';
import { BackNavigation } from '../../core/back-navigation.service';
import { CustomerService } from '../../core/customer.service';
import { TripKindValue } from '../../core/document.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { PricingService, PricingSettings } from '../../core/pricing.service';
import { CreatedTrip, TripOrderService, TripPricing } from '../../core/trip-order.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { CustomerPickerComponent, PickedCustomer } from '../../shared/customer-picker.component';
import { OLD_FLOW } from '../../core/rebuild';
import { FormErrorsDirective } from '../../shared/form-errors.directive';

/**
 * „Neue Fahrt“: der eine Einstieg für eine einzelne Fahrt, erreichbar von Fahrtaufträgen, Reisen, Belegen, Plantafel und Kunden. Es entsteht
 * das Angebot oder, wenn der Kunde schon zugesagt hat, der Auftrag mit einem Fahrtauftrag je Bus. Die Reise legt der Server dazu an.
 */
@Component({
  selector: 'app-new-trip',
  imports: [FormErrorsDirective, FormsModule, RouterLink, CustomerPickerComponent, HelpLinkComponent],
  templateUrl: './new-trip.component.html',
  host: { class: 'form-page form-page-record' },
})
export class NewTripComponent implements OnInit {
  private api = inject(TripOrderService);
  private customers = inject(CustomerService);
  private prices = inject(PricingService);
  private auth = inject(AuthService);
  private route = inject(ActivatedRoute);
  private router = inject(Router);
  private backNav = inject(BackNavigation);

  canPlan = computed(() => ['admin', 'disponent'].includes(this.auth.user()?.role ?? ''));

  /** Festpreis oder nach Strecke: Das lässt sich später nicht wechseln, deshalb ist nichts vorgewählt. */
  pricing = signal<TripPricing | null>(null);
  byRoute = computed(() => this.pricing() === 'strecke');
  customer = signal<PickedCustomer | null>(null);
  pickup = '';
  destination = '';
  from = '';
  to = '';
  oneWay = signal(false);
  abroad = signal(false);
  vehicleType = 'reisebus';
  buses = signal(1);
  confirmed = signal(false);
  price: number | null = null;
  tripKind: TripKindValue = 'gelegenheit';

  readonly oldFlow = OLD_FLOW;
  vehicleTypes = signal<PricingSettings['vehicle_types']>([]);
  tripKinds = signal<PricingSettings['trip_kinds']>([]);
  /** Fehler je Feld, am Feld rot */
  errors = signal<Record<string, string>>({});
  error = signal<string | null>(null);
  saving = signal(false);

  /** Von der Kundenseite aus vorgewählt: Das zählt noch nicht als Eingabe. */
  private preset: string | null = null;
  /** Die Rückkehr folgt der Abreise, bis jemand sie selbst einträgt. */
  private toTouched = false;
  private done = false;

  get dirty(): boolean {
    return (this.customer()?.id ?? null) !== this.preset || [this.pickup, this.destination, this.from, this.to].some((v) => v.trim() !== '')
      || (this.pricing() !== null && this.canPlan()) || this.price !== null || this.buses() !== 1 || this.confirmed() || this.oneWay() || this.abroad() || this.vehicleType !== 'reisebus' || this.tripKind !== 'gelegenheit';
  }

  ngOnInit() {
    // Strecken plant nur die Disposition
    if (!this.canPlan()) this.pricing.set('fest');
    this.prices.get().subscribe((p) => {
      this.tripKinds.set(p.trip_kinds);
      this.vehicleTypes.set(p.vehicle_types);
    });
    const id = this.route.snapshot.queryParamMap.get('kunde');
    if (!id) return;
    // Schlägt das Laden fehl, bleibt das Feld leer und der Kunde wird von Hand gewählt.
    this.customers.get(id).subscribe({
      next: (c) => {
        if (this.customer()) return;
        this.preset = c.id;
        this.customer.set({
          id: c.id, display_name: c.display_name, customer_number: c.customer_number, company_name: c.company_name,
          first_name: c.first_name, last_name: c.last_name, postal_code: c.postal_code, city: c.city,
        });
      },
      error: () => undefined,
    });
  }

  choosePricing(way: TripPricing) {
    this.pricing.set(way);
    // Der Preis gehört zum Festpreis: Nach Strecke ist er kein Fehler mehr
    this.errors.update(({ billing: _done, price, ...rest }) => (price && way === 'fest' ? { ...rest, price } : rest));
    if (!Object.keys(this.errors()).length) this.error.set(null);
  }

  pickCustomer(c: PickedCustomer) {
    this.customer.set(c);
    this.errors.update(({ customer_id: _gone, ...rest }) => rest);
  }

  fromChanged(from: string) {
    this.from = from;
    if (from && (!this.toTouched || !this.to || this.to < from)) this.to = from;
  }

  toChanged(to: string) {
    this.to = to;
    this.toTouched = to !== '';
  }

  save() {
    this.error.set(null);
    const customer = this.customer();
    const buses = Number(this.buses());
    const pricing = this.pricing();
    const errors: Record<string, string> = {
      ...(pricing ? {} : { billing: 'Bitte wählen, wie die Fahrt abgerechnet wird.' }),
      ...(customer ? {} : { customer_id: 'Bitte einen Kunden wählen.' }),
      ...(this.pickup.trim() ? {} : { pickup_place: 'Bitte den Abholort angeben.' }),
      ...(this.destination.trim() ? {} : { destination: 'Bitte das Ziel angeben.' }),
      ...(this.from ? {} : { date_from: 'Bitte das Abreisedatum angeben.' }),
      ...(this.to ? {} : { date_to: 'Bitte das Rückkehrdatum angeben.' }),
      ...(this.from && this.to && this.to < this.from ? { date_to: 'Die Rückkehr liegt vor der Abreise.' } : {}),
      ...(Number.isInteger(buses) && buses >= 1 && buses <= 20 ? {} : { buses: 'Bitte 1 bis 20 Busse angeben.' }),
      ...(this.byRoute() ? {} : this.price === null ? (this.confirmed() ? { price: 'Bitte den vereinbarten Preis angeben.' } : {}) : this.price > 0 ? {} : { price: 'Der Preis muss größer als 0 sein.' }),
    };
    this.errors.set(errors);
    if (!customer || !pricing || Object.keys(errors).length) {
      this.error.set('Bitte die markierten Felder korrigieren.');
      return;
    }
    this.saving.set(true);
    this.api
      .createTrip({
        pricing, customer_id: customer.id, pickup_place: this.pickup.trim(), destination: this.destination.trim(), date_from: this.from, date_to: this.to,
        one_way: this.oneWay(), abroad: this.abroad(), vehicle_type: this.vehicleType, buses,
        ...(this.byRoute() ? {} : { price: this.price, trip_kind: this.tripKind, confirmed: this.confirmed() }),
      })
      .subscribe({
        next: (created) => this.show(created),
        error: (e: HttpErrorResponse) => {
          this.saving.set(false);
          this.errors.set(fieldErrors(e));
          this.error.set(httpErrorText(e, 'Die Fahrt konnte nicht angelegt werden.'));
        },
      });
  }

  /** Nach Strecke: weiter zur Reise, dort wird je Bus geplant. Zugesagt: weiter zum (ersten) Fahrtauftrag, sonst zum Angebot */
  private show(created: CreatedTrip) {
    this.done = true;
    const order = created.trip_order_ids[0];
    if (created.journey_id) void this.router.navigate(['/reisen', created.journey_id]);
    else if (order) void this.router.navigate(['/fahrtauftraege', order], { state: { created } });
    else void this.router.navigate(['/belege', created.document_id]);
  }

  canLeave = useFormPage({
    unsaved: () => !this.done && this.dirty,
    save: () => {
      if (!this.saving()) this.save();
    },
  });

  reset() {
    this.pricing.set(this.canPlan() ? null : 'fest');
    this.preset = null;
    this.customer.set(null);
    this.pickup = this.destination = this.from = this.to = '';
    this.toTouched = false;
    this.oneWay.set(false);
    this.abroad.set(false);
    this.vehicleType = 'reisebus';
    this.buses.set(1);
    this.confirmed.set(false);
    this.price = null;
    this.tripKind = 'gelegenheit';
    this.errors.set({});
    this.error.set(null);
  }

  /** „Zurück“: dorthin, wo man hergekommen ist. */
  back() {
    void this.backNav.back('/fahrtauftraege');
  }
}
