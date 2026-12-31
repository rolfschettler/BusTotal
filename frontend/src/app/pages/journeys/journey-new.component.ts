import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, inject, signal, viewChild } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router } from '@angular/router';
import { BackNavigation } from '../../core/back-navigation.service';
import { CustomerService } from '../../core/customer.service';
import { useFormPage } from '../../core/form-page';
import { fieldErrors, httpErrorText } from '../../core/http-error';
import { JourneyService } from '../../core/journey.service';
import { FormErrorsDirective } from '../../shared/form-errors.directive';
import { HelpLinkComponent } from '../../help/help-link.component';
import { CustomerPickerComponent, PickedCustomer } from '../../shared/customer-picker.component';

/**
 * „Neue Reise planen“: Titel und (freiwillig) Kunde. Danach geht es mit der ersten Fahrt weiter; die übrigen
 * kommen auf der Reise hinzu, am Ende entsteht das Angebot. Formular nach docs/ClaudeCodePatterns/EditFormPattern.md (Drittelraster, Tastenleiste unten).
 */
@Component({
  selector: 'app-journey-new',
  imports: [FormErrorsDirective, FormsModule, CustomerPickerComponent, HelpLinkComponent],
  templateUrl: './journey-new.component.html',
  host: { class: 'form-page' },
})
export class JourneyNewComponent implements OnInit {
  private route = inject(ActivatedRoute);
  private customers = inject(CustomerService);
  private api = inject(JourneyService);
  private router = inject(Router);
  private backNav = inject(BackNavigation);

  title = '';
  customer = signal<PickedCustomer | null>(null);
  private picker = viewChild(CustomerPickerComponent);
  submitted = signal(false);
  saving = signal(false);
  error = signal<string | null>(null);
  errors = signal<Record<string, string>>({});

  /** Von der Kundenseite aus vorgewählt: Das zählt noch nicht als Eingabe. */
  private preset: string | null = null;

  get dirty(): boolean {
    return this.title.trim() !== '' || !!this.picker()?.query().trim() || (this.customer()?.id ?? null) !== this.preset;
  }

  ngOnInit() {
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

  save() {
    this.submitted.set(true);
    this.error.set(null);
    if (!this.title.trim()) {
      this.error.set('Bitte einen Namen für die Reise eingeben.');
      return;
    }
    // Getippt, aber nicht ausgewählt: Der Kunde ginge sonst ohne Hinweis verloren
    if (!this.customer() && this.picker()?.query().trim()) {
      this.errors.set({ customer_id: 'Bitte den Kunden aus der Liste wählen oder das Feld leeren.' });
      this.error.set('Der Kunde ist noch nicht ausgewählt.');
      return;
    }
    this.errors.set({});
    this.saving.set(true);
    this.api.create(this.title.trim(), this.customer()?.id ?? null).subscribe({
      next: (j) => {
        this.created = true; // angelegt: beim Weiterleiten nicht nachfragen
        void this.router.navigate(['/reisen', j.id, 'fahrt']);
      },
      error: (e: HttpErrorResponse) => {
        this.saving.set(false);
        this.errors.set(fieldErrors(e));
        this.error.set(httpErrorText(e, 'Die Reise konnte nicht angelegt werden.'));
      },
    });
  }

  private created = false;
  canLeave = useFormPage({
    unsaved: () => !this.created && this.dirty,
    save: () => {
      if (!this.saving()) this.save();
    },
  });

  /** „Zurück“: dorthin, wo man hergekommen ist. */
  back() {
    void this.backNav.back('/reisen');
  }

  cancel() {
    this.title = '';
    this.preset = null;
    this.customer.set(null);
    this.submitted.set(false);
    this.error.set(null);
    this.errors.set({});
    this.picker()?.onSearch('');
  }
}
