import { DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { Router } from '@angular/router';
import { BackNavigation } from '../../core/back-navigation.service';
import { TripKindValue } from '../../core/document.service';
import { DriverChoice, DriverService } from '../../core/driver.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { PricingService, PricingSettings } from '../../core/pricing.service';
import { TripOrderService } from '../../core/trip-order.service';
import { VehicleChoice, VehicleService } from '../../core/vehicle.service';
import { HelpLinkComponent } from '../../help/help-link.component';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { CustomerPickerComponent, PickedCustomer } from '../../shared/customer-picker.component';
import { EmptyDateDirective } from '../../shared/empty-date.directive';
import { seriesDates, seriesMessage } from './series-dates';

/** „Regelmäßige Fahrten anlegen“ (Werksverkehr): je gewähltem Termin entsteht ein Fahrtauftrag ohne Reise. */
@Component({
  selector: 'app-regular-trips',
  imports: [FormErrorsDirective, DatePipe, FormsModule, CustomerPickerComponent, HelpLinkComponent, EmptyDateDirective],
  templateUrl: './regular-trips.component.html',
  host: { class: 'form-page' },
})
export class RegularTripsComponent implements OnInit {
  private api = inject(TripOrderService);
  private pricing = inject(PricingService);
  private vehicleApi = inject(VehicleService);
  private driverApi = inject(DriverService);
  private router = inject(Router);
  private backNav = inject(BackNavigation);

  readonly days = [
    { value: 1, label: 'Mo' }, { value: 2, label: 'Di' }, { value: 3, label: 'Mi' }, { value: 4, label: 'Do' },
    { value: 5, label: 'Fr' }, { value: 6, label: 'Sa' }, { value: 7, label: 'So' },
  ];

  customer = signal<PickedCustomer | null>(null);
  title = '';
  pickup = '';
  destination = '';
  price: number | null = null;
  tripKind: TripKindValue = 'gelegenheit';
  depotTime = '';
  stagingTime = '';
  time = '';
  arrivalTime = '';
  backTime = '';
  backArrivalTime = '';
  returnPlace = '';
  returnTime = '';
  vehicleId = '';
  driverId = '';
  from = signal('');
  to = signal('');
  weekdays = signal<number[]>([1, 2, 3, 4, 5]);
  skipped = signal<ReadonlySet<string>>(new Set());
  dates = computed(() => seriesDates(this.from(), this.to(), this.weekdays()));
  chosen = computed(() => this.dates().filter((d) => !this.skipped().has(d)));

  tripKinds = signal<PricingSettings['trip_kinds']>([]);
  vehicles = signal<VehicleChoice[]>([]);
  drivers = signal<DriverChoice[]>([]);
  /** Fehler je Feld, am Feld rot */
  errors = signal<Record<string, string>>({});
  saving = signal(false);
  error = signal<string | null>(null);

  private done = false;

  ngOnInit() {
    this.pricing.get().subscribe((p) => this.tripKinds.set(p.trip_kinds));
    this.vehicleApi.choices().subscribe((v) => this.vehicles.set(v));
    this.driverApi.choices().subscribe((d) => this.drivers.set(d));
  }

  pickCustomer(c: PickedCustomer) {
    this.customer.set(c);
    this.clearError('customer_id');
  }

  private clearError(key: string) {
    this.errors.update(({ [key]: _gone, ...rest }) => rest);
  }

  toggleDay(day: number) {
    this.clearError('dates');
    this.weekdays.update((d) => (d.includes(day) ? d.filter((x) => x !== day) : [...d, day]));
  }

  toggleDate(date: string) {
    this.clearError('dates');
    this.skipped.update((s) => {
      const next = new Set(s);
      if (!next.delete(date)) next.add(date);
      return next;
    });
  }

  save() {
    this.error.set(null);
    const customer = this.customer();
    const errors: Record<string, string> = {
      ...(customer ? {} : { customer_id: 'Bitte einen Kunden wählen.' }),
      ...(this.title.trim() ? {} : { title: 'Bitte eine Bezeichnung angeben.' }),
      ...(this.destination.trim() ? {} : { destination: 'Bitte das Ziel angeben.' }),
      ...(this.price! > 0 ? {} : { unit_price: 'Bitte den Preis je Fahrt angeben.' }),
      ...(this.from() ? {} : { from: 'Bitte den ersten Tag angeben.' }),
      ...(this.to() ? {} : { to: 'Bitte den letzten Tag angeben.' }),
      ...(this.from() && this.to() && this.to() < this.from() ? { to: 'Der letzte Tag liegt vor dem ersten.' } : {}),
      ...(this.depotTime ? {} : { depot_time: 'Bitte die Uhrzeit angeben.' }),
      ...(this.returnTime ? {} : { return_time: 'Bitte die Uhrzeit angeben.' }),
    };
    if (!errors['from'] && !errors['to'] && !this.chosen().length) errors['dates'] = 'So entsteht keine Fahrt. Bitte mindestens einen Wochentag im Zeitraum wählen.';
    this.errors.set(errors);
    if (!customer || Object.keys(errors).length) {
      this.error.set('Bitte die markierten Felder korrigieren.');
      return;
    }
    this.saving.set(true);
    this.api
      .createSeries({
        customer_id: customer.id, title: this.title.trim(), pickup_place: this.pickup.trim() || null, destination: this.destination.trim(), unit_price: this.price!, trip_kind: this.tripKind,
        dates: this.chosen(),
        depot_time: this.depotTime, staging_time: this.stagingTime || null, time: this.time || null, arrival_time: this.arrivalTime || null, back_time: this.backTime || null, back_arrival_time: this.backArrivalTime || null, return_place: this.returnPlace.trim() || null, return_time: this.returnTime, vehicle_id: this.vehicleId || null, driver_id: this.driverId || null,
      })
      .subscribe({
        next: (r) => {
          this.done = true;
          void this.router.navigate(['/fahrtauftraege'], { state: { seriesMessage: seriesMessage(r.created, r.skipped) } });
        },
        error: (e: HttpErrorResponse) => {
          this.saving.set(false);
          this.errors.set(fieldErrors(e));
          this.error.set(httpErrorText(e, 'Die Fahrten konnten nicht angelegt werden.'));
        },
      });
  }

  canLeave = useFormPage({
    unsaved: () => !this.done && (!!this.customer() || this.title.trim() !== '' || this.destination.trim() !== '' || this.pickup.trim() !== '' || this.price !== null || this.from() !== ''),
    save: () => {
      if (!this.saving()) this.save();
    },
  });

  back() {
    void this.backNav.back('/fahrtauftraege');
  }
}
