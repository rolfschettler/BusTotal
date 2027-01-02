import { Component, computed, input } from '@angular/core';
import { RouterLink } from '@angular/router';
import { NameParts } from './customer-name.component';

/**
 * Für wen ist das? Kunde im Kopf eines Vorgangs (Beleg, Reise, Fahrtauftrag), der Name führt zum Kunden.
 *
 *   <app-customer-line [customer]="d.customer" />   direkt in .form-head
 */
@Component({
  selector: 'app-customer-line',
  imports: [RouterLink],
  host: { class: 'form-meta form-customer' },
  template: `Kunde: <a [routerLink]="['/kunden', customer().id]" title="Kunden öffnen">{{ customer().display_name }}</a>@if (note()) { <span class="note">{{ note() }}</span> }`,
})
export class CustomerLineComponent {
  customer = input.required<NameParts & { id: string }>();
  protected note = computed(() => {
    const c = this.customer();
    return [[c.postal_code, c.city].filter(Boolean).join(' '), c.customer_number].filter(Boolean).join(' · ');
  });
}
