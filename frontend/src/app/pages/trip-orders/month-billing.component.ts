import { CurrencyPipe, DatePipe } from '@angular/common';
import { HttpErrorResponse } from '@angular/common/http';
import { Component, OnInit, computed, inject, signal } from '@angular/core';
import { FormsModule } from '@angular/forms';
import { ActivatedRoute, Router, RouterLink } from '@angular/router';
import { BackNavigation } from '../../core/back-navigation.service';
import { httpErrorText } from '../../core/http-error';
import { BillingGroup, TripOrderService } from '../../core/trip-order.service';
import { HelpLinkComponent } from '../../help/help-link.component';

/** „Monatsrechnung“: offene regelmäßige Fahrten je Kunde und Monat auswählen und als Rechnungsentwurf übernehmen. */
@Component({
  selector: 'app-month-billing',
  imports: [CurrencyPipe, DatePipe, FormsModule, RouterLink, HelpLinkComponent],
  templateUrl: './month-billing.component.html',
  host: { class: 'form-page form-page-record' },
})
export class MonthBillingComponent implements OnInit {
  private api = inject(TripOrderService);
  private router = inject(Router);
  private route = inject(ActivatedRoute);
  private backNav = inject(BackNavigation);

  groups = signal<BillingGroup[]>([]);
  selected = signal('');
  skipped = signal<ReadonlySet<string>>(new Set());
  loading = signal(true);
  working = signal(false);
  error = signal<string | null>(null);

  group = computed(() => this.groups().find((g) => this.key(g) === this.selected()) ?? null);
  chosen = computed(() => (this.group()?.trips ?? []).filter((t) => !this.skipped().has(t.id)));
  sum = computed(() => this.chosen().flatMap((t) => [t.net, ...t.extras.map((e) => e.net)]).reduce((cents, net) => cents + Math.round(Number(net) * 100), 0) / 100);

  ngOnInit() {
    this.load();
  }

  key(g: BillingGroup): string {
    return `${g.customer.id}|${g.month}`;
  }

  monthLabel(month: string): string {
    return new Date(`${month}-01T00:00:00`).toLocaleDateString('de-DE', { month: 'long', year: 'numeric' });
  }

  choose(key: string) {
    this.selected.set(key);
    this.skipped.set(new Set());
    this.error.set(null);
  }

  toggle(id: string) {
    this.skipped.update((s) => {
      const next = new Set(s);
      if (!next.delete(id)) next.add(id);
      return next;
    });
  }

  create() {
    this.working.set(true);
    this.error.set(null);
    this.api.createMonthInvoice(this.chosen().map((t) => t.id)).subscribe({
      next: (r) => void this.router.navigate(['/belege', r.id]),
      error: (e: HttpErrorResponse) => {
        this.working.set(false);
        this.error.set(httpErrorText(e, 'Die Rechnung konnte nicht erstellt werden.'));
      },
    });
  }

  back() {
    void this.backNav.back('/fahrtauftraege');
  }

  private load() {
    this.api.billingGroups().subscribe({
      next: (groups) => {
        this.groups.set(groups);
        // Von einer Fahrt aus: ihr Kunde und ihr Monat. Sonst der älteste Monat
        const query = this.route.snapshot.queryParamMap;
        const wanted = groups.find((g) => this.key(g) === `${query.get('kunde')}|${query.get('monat')}`) ?? groups[0];
        this.selected.set(wanted ? this.key(wanted) : '');
        this.loading.set(false);
      },
      error: (e: HttpErrorResponse) => {
        this.error.set(httpErrorText(e, 'Die offenen Fahrten konnten nicht geladen werden.'));
        this.loading.set(false);
      },
    });
  }
}
