import { Routes } from '@angular/router';
import { authGuard, guestGuard, passwordChangeGuard, roleGuard } from './core/auth.guard';
import { unsavedGuard } from './core/unsaved.guard';
import { planningLeaveGuard } from './pages/route-planning/leave.guard';

// data.help = "thema#sprungmarke": Das Hilfethema der Seite. Es steuert das Fragezeichen in der
// Kopfleiste. Die Hilfetexte liegen unter public/help/<thema>.md.
export const routes: Routes = [
  {
    path: 'login',
    canActivate: [guestGuard],
    loadComponent: () => import('./pages/login/login.component').then((m) => m.LoginComponent),
  },
  {
    path: '',
    canActivate: [authGuard],
    // Solange das vorläufige Passwort gilt, ist nur "Mein Konto" erreichbar.
    canActivateChild: [passwordChangeGuard],
    loadComponent: () => import('./layout/layout.component').then((m) => m.LayoutComponent),
    children: [
      {
        path: '',
        pathMatch: 'full',
        data: { help: 'start#startseite' },
        loadComponent: () => import('./pages/dashboard/dashboard.component').then((m) => m.DashboardComponent),
      },
      {
        path: 'kunden',
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        children: [
          {
            path: '',
            pathMatch: 'full',
            // fullPage: Die Liste füllt die Fläche und scrollt selbst
            data: { help: 'kunden#kundenliste', fullPage: true },
            loadComponent: () => import('./pages/customers/customer-list.component').then((m) => m.CustomerListComponent),
          },
          {
            path: 'neu',
            canDeactivate: [unsavedGuard],
            data: { help: 'kunden#kunde-anlegen' },
            loadComponent: () => import('./pages/customers/customer-form.component').then((m) => m.CustomerFormComponent),
          },
          {
            path: ':id',
            canDeactivate: [unsavedGuard],
            data: { help: 'kunden#stammdaten' },
            loadComponent: () => import('./pages/customers/customer-form.component').then((m) => m.CustomerFormComponent),
          },
        ],
      },
      {
        path: 'plantafel',
        // Einteilen: Admin und Disponent; die Buchhaltung sieht nur die Busse
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        canDeactivate: [unsavedGuard],
        data: { help: 'fahrten#plantafel', fullPage: true },
        loadComponent: () => import('./pages/dispatch/dispatch-board.component').then((m) => m.DispatchBoardComponent),
      },
      {
        path: 'fahrtauftraege',
        // Lesen: Admin, Disponent, Buchhaltung; disponieren und ausgeben Admin und Disponent (das Formular sperrt sich selbst).
        // Fahrtaufträge entstehen mit der festgeschriebenen Auftragsbestätigung; nur regelmäßige Fahrten (Werksverkehr) legt man hier an.
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        children: [
          {
            path: '',
            pathMatch: 'full',
            data: { help: 'fahrten#fahrtauftrag', fullPage: true },
            loadComponent: () => import('./pages/trip-orders/trip-order-list.component').then((m) => m.TripOrderListComponent),
          },
          {
            // Einzelne Fahrt: Angebot oder Auftrag, dieselben Rechte wie bei Belegen
            path: 'neu',
            canDeactivate: [unsavedGuard],
            data: { help: 'fahrten#neue-fahrt' },
            loadComponent: () => import('./pages/trip-orders/new-trip.component').then((m) => m.NewTripComponent),
          },
          {
            path: 'regelmaessig',
            canDeactivate: [unsavedGuard],
            canActivate: [roleGuard('admin', 'disponent')],
            data: { help: 'fahrten#regelmaessige-fahrten' },
            loadComponent: () => import('./pages/trip-orders/regular-trips.component').then((m) => m.RegularTripsComponent),
          },
          {
            path: 'monatsrechnung',
            data: { help: 'belege#monatsrechnung' },
            loadComponent: () => import('./pages/trip-orders/month-billing.component').then((m) => m.MonthBillingComponent),
          },
          {
            path: ':id/rueckerfassung',
            canDeactivate: [unsavedGuard],
            data: { help: 'fahrten#rueckerfassung' },
            loadComponent: () => import('./pages/trip-orders/trip-report.component').then((m) => m.TripReportComponent),
          },
          {
            path: ':id',
            canDeactivate: [unsavedGuard],
            data: { help: 'fahrten#fahrtauftrag' },
            loadComponent: () => import('./pages/trip-orders/trip-order-form.component').then((m) => m.TripOrderFormComponent),
          },
        ],
      },
      {
        path: 'reisen',
        // Lesen: Admin, Disponent, Buchhaltung. Planen (anlegen, Strecken, Angebot): Admin und Disponent. Eine Reise wird von Hand geplant
        // oder entsteht mit dem Kurzweg „Angebot erstellen“ aus der Streckenplanung.
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        children: [
          {
            path: '',
            pathMatch: 'full',
            data: { help: 'belege#reisen', fullPage: true },
            loadComponent: () => import('./pages/journeys/journey-list.component').then((m) => m.JourneyListComponent),
          },
          {
            // Neue Reise von Hand planen: nur Admin und Disponent
            path: 'neu',
            canDeactivate: [unsavedGuard],
            canActivate: [roleGuard('admin', 'disponent')],
            data: { help: 'belege#reisen' },
            loadComponent: () => import('./pages/journeys/journey-new.component').then((m) => m.JourneyNewComponent),
          },
          {
            // Fahrt zur Reise hinzufügen: nur Admin und Disponent
            path: ':id/fahrt',
            canDeactivate: [unsavedGuard],
            canActivate: [roleGuard('admin', 'disponent')],
            data: { help: 'fahrten#reise-sammeln' },
            loadComponent: () => import('./pages/journeys/ride-form.component').then((m) => m.RideFormComponent),
          },
          {
            // Fahrt mit Festpreis ändern: nur Admin und Disponent
            path: ':id/fahrt/:section',
            canDeactivate: [unsavedGuard],
            canActivate: [roleGuard('admin', 'disponent')],
            data: { help: 'fahrten#reise-sammeln' },
            loadComponent: () => import('./pages/journeys/ride-form.component').then((m) => m.RideFormComponent),
          },
          {
            path: ':id',
            data: { help: 'belege#reisen' },
            loadComponent: () => import('./pages/journeys/journey-detail.component').then((m) => m.JourneyDetailComponent),
          },
        ],
      },
      {
        path: 'tour-archiv',
        // Lesen: Admin, Disponent, Buchhaltung. Löschen und Planen dürfen nur Admin und Disponent (Liste und Server prüfen das).
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        data: { help: 'strecken#tour-archiv-liste', fullPage: true },
        loadComponent: () => import('./pages/trips/trip-list.component').then((m) => m.TripListComponent),
      },
      {
        path: 'belege',
        // Entwürfe: Admin, Disponent, Buchhaltung. Festschreiben und Stornieren nur Admin und Buchhaltung (Formular und Server prüfen das).
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        children: [
          {
            path: '',
            pathMatch: 'full',
            data: { help: 'belege#vorgaenge', fullPage: true },
            loadComponent: () => import('./pages/documents/process-list.component').then((m) => m.ProcessListComponent),
          },
          {
            path: 'einzeln',
            data: { help: 'belege#belegliste', fullPage: true },
            loadComponent: () => import('./pages/documents/document-list.component').then((m) => m.DocumentListComponent),
          },
          {
            path: 'neu',
            canDeactivate: [unsavedGuard],
            data: { help: 'belege#beleg-anlegen' },
            loadComponent: () => import('./pages/documents/document-form.component').then((m) => m.DocumentFormComponent),
          },
          {
            path: ':id',
            canDeactivate: [unsavedGuard],
            data: { help: 'belege#entwurf-und-festschreiben' },
            loadComponent: () => import('./pages/documents/document-form.component').then((m) => m.DocumentFormComponent),
          },
        ],
      },
      {
        path: 'fahrzeuge',
        // Lesen: Admin, Disponent, Buchhaltung. Ändern dürfen nur Admin und Disponent (Formular und Server prüfen das).
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        children: [
          {
            path: '',
            pathMatch: 'full',
            data: { help: 'fuhrpark#fahrzeugliste', fullPage: true },
            loadComponent: () => import('./pages/vehicles/vehicle-list.component').then((m) => m.VehicleListComponent),
          },
          {
            path: 'neu',
            canActivate: [roleGuard('admin', 'disponent')],
            canDeactivate: [unsavedGuard],
            data: { help: 'fuhrpark#fahrzeug-anlegen' },
            loadComponent: () => import('./pages/vehicles/vehicle-form.component').then((m) => m.VehicleFormComponent),
          },
          {
            path: ':id',
            canDeactivate: [unsavedGuard],
            data: { help: 'fuhrpark#stammdaten' },
            loadComponent: () => import('./pages/vehicles/vehicle-form.component').then((m) => m.VehicleFormComponent),
          },
        ],
      },
      {
        path: 'fahrer',
        // Personendaten: nur Administrator und Disponent (der Server prüft zusätzlich).
        canActivate: [roleGuard('admin', 'disponent')],
        children: [
          {
            path: '',
            pathMatch: 'full',
            data: { help: 'fahrer#fahrerliste', fullPage: true },
            loadComponent: () => import('./pages/drivers/driver-list.component').then((m) => m.DriverListComponent),
          },
          {
            path: 'neu',
            canDeactivate: [unsavedGuard],
            data: { help: 'fahrer#fahrer-anlegen' },
            loadComponent: () => import('./pages/drivers/driver-form.component').then((m) => m.DriverFormComponent),
          },
          {
            path: ':id',
            canDeactivate: [unsavedGuard],
            data: { help: 'fahrer#stammdaten' },
            loadComponent: () => import('./pages/drivers/driver-form.component').then((m) => m.DriverFormComponent),
          },
        ],
      },
      {
        path: 'streckenplanung',
        // Ruft einen externen Routing-Dienst auf (Kontingent): nur Administrator und Disponent (der Server prüft zusätzlich).
        canActivate: [roleGuard('admin', 'disponent')],
        // Ungespeicherte Eingaben gehen beim Verlassen verloren: vorher nachfragen
        canDeactivate: [planningLeaveGuard],
        data: { help: 'strecken#streckenplanung' },
        loadComponent: () => import('./pages/route-planning/route-planning.component').then((m) => m.RoutePlanningComponent),
      },
      {
        path: 'einstellungen',
        canActivate: [roleGuard('admin', 'disponent', 'buchhaltung')],
        canDeactivate: [unsavedGuard],
        data: { help: 'einstellungen#firmendaten' },
        loadComponent: () => import('./pages/settings/settings.component').then((m) => m.SettingsComponent),
      },
      {
        path: 'konto',
        canDeactivate: [unsavedGuard],
        data: { help: 'benutzer#passwort-aendern' },
        loadComponent: () => import('./pages/account/account.component').then((m) => m.AccountComponent),
      },
      {
        path: 'benutzer',
        canActivate: [roleGuard('admin')],
        canDeactivate: [unsavedGuard],
        data: { help: 'benutzer#benutzerliste', fullPage: true },
        loadComponent: () => import('./pages/users/users.component').then((m) => m.UsersComponent),
      },
      {
        path: 'datensicherung',
        canActivate: [roleGuard('admin')],
        children: [
          {
            path: '',
            pathMatch: 'full',
            // Solange gesichert oder wiederhergestellt wird, bleibt man auf der Seite (sonst ginge das Ergebnis verloren)
            canDeactivate: [unsavedGuard],
            data: { help: 'datensicherung#datensicherung' },
            loadComponent: () => import('./pages/backup/backup-page.component').then((m) => m.BackupPageComponent),
          },
          {
            path: 'technik',
            canDeactivate: [unsavedGuard],
            data: { help: 'datensicherung#server' },
            loadComponent: () => import('./pages/backup/backup-tech-page.component').then((m) => m.BackupTechPageComponent),
          },
        ],
      },
      {
        path: 'hilfe',
        children: [
          { path: '', pathMatch: 'full', redirectTo: 'start' },
          {
            path: ':topic',
            loadComponent: () => import('./help/help-page.component').then((m) => m.HelpPageComponent),
          },
        ],
      },
    ],
  },
  { path: '**', redirectTo: '' },
];
