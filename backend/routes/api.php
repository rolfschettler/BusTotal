<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BackupController;
use App\Http\Controllers\Api\BackupDocumentController;
use App\Http\Controllers\Api\BrandingController;
use App\Http\Controllers\Api\ContactNoteController;
use App\Http\Controllers\Api\CustomerChildController;
use App\Http\Controllers\Api\CustomerController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DepotController;
use App\Http\Controllers\Api\DocumentController;
use App\Http\Controllers\Api\DocumentPaymentController;
use App\Http\Controllers\Api\DriverAbsenceController;
use App\Http\Controllers\Api\DriverController;
use App\Http\Controllers\Api\JourneyController;
use App\Http\Controllers\Api\MailController;
use App\Http\Controllers\Api\MailSettingsController;
use App\Http\Controllers\Api\NewTripController;
use App\Http\Controllers\Api\PricingController;
use App\Http\Controllers\Api\ProcessController;
use App\Http\Controllers\Api\RegularTripController;
use App\Http\Controllers\Api\RideController;
use App\Http\Controllers\Api\RouteController;
use App\Http\Controllers\Api\ServiceSettingsController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\Superadmin\AuthController as SuperadminAuthController;
use App\Http\Controllers\Api\Superadmin\TenantController as SuperadminTenantController;
use App\Http\Controllers\Api\SystemController;
use App\Http\Controllers\Api\TripController;
use App\Http\Controllers\Api\TripOrderController;
use App\Http\Controllers\Api\TripReportController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\VehicleBlockController;
use App\Http\Controllers\Api\VehicleController;
use App\Http\Controllers\Api\WorkListController;
use Illuminate\Support\Facades\Route;

Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:5,1');

// Betreiber-Oberfläche: gibt es nur an der Betreiber-Adresse (admin.<basis>), siehe ResolveTenant.
Route::prefix('superadmin')->group(function () {
    Route::post('/login', [SuperadminAuthController::class, 'login'])->middleware('throttle:5,1');

    Route::middleware(['auth:superadmin', 'superadmin.ok'])->group(function () {
        Route::post('/logout', [SuperadminAuthController::class, 'logout']);
        Route::get('/me', [SuperadminAuthController::class, 'me']);
        Route::post('/me/password', [SuperadminAuthController::class, 'changePassword'])->middleware('throttle:5,1');

        // Firmen werden nie gelöscht, nur gesperrt.
        Route::get('/tenants', [SuperadminTenantController::class, 'index']);
        Route::post('/tenants', [SuperadminTenantController::class, 'store']);
        Route::put('/tenants/{tenant}', [SuperadminTenantController::class, 'update']);
        Route::post('/tenants/{tenant}/migrate', [SuperadminTenantController::class, 'migrate']);
        Route::post('/tenants/{tenant}/admin', [SuperadminTenantController::class, 'createAdmin']);
        Route::get('/tenants/{tenant}/admins', [SuperadminTenantController::class, 'admins']);
        Route::post('/tenants/{tenant}/admins/{user}/password', [SuperadminTenantController::class, 'showAdminPassword']);
        Route::post('/tenants/{tenant}/admins/{user}/password/reset', [SuperadminTenantController::class, 'resetAdminPassword']);
    });
});

// Öffentlich: Name, Farbe und Logo für die Login-Seite.
Route::get('/branding', [BrandingController::class, 'show']);
Route::get('/branding/logo', [BrandingController::class, 'logo']);

// account.ok: gesperrte Benutzer fliegen sofort raus; wer noch das vorläufige Passwort hat,
// darf nur sein Passwort ändern.
Route::middleware(['auth:sanctum', 'account.ok'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    // Hilfeseite, für alle Benutzer: Version des Programms und Stand der Datenbank
    Route::get('/version', [SystemController::class, 'version']);
    Route::post('/me/password', [AccountController::class, 'changePassword'])->middleware('throttle:5,1');

    // Datensicherung (docs/DATENSICHERUNG.md): bleibt auch im Wartungsmodus erreichbar, damit sich ein abgebrochenes
    // Wiederherstellen beheben lässt.
    Route::middleware('role:admin')->group(function () {
        Route::get('/dashboard/backup', [SystemController::class, 'reminder']);
        Route::get('/system', [SystemController::class, 'status']);
        Route::post('/system/update-database', [SystemController::class, 'updateDatabase']);
        Route::post('/system/maintenance-off', [SystemController::class, 'maintenanceOff']);

        Route::get('/backups', [BackupController::class, 'index']);
        Route::post('/backups', [BackupController::class, 'store']);
        Route::post('/backups/upload', [BackupController::class, 'upload']);
        Route::post('/backups/restore-file', [BackupController::class, 'restoreFile']);
        Route::get('/backups/lost-documents', [BackupController::class, 'lostDocuments']);
        Route::get('/backups/{name}/download', [BackupController::class, 'download']);
        Route::post('/backups/{name}/restore', [BackupController::class, 'restore']);

        // Dokumente für die Sicherung auf einen PC
        Route::get('/backup-documents', [BackupDocumentController::class, 'index']);
        Route::get('/backup-documents/file', [BackupDocumentController::class, 'show']);
        Route::post('/backup-documents/file', [BackupDocumentController::class, 'store']);
        Route::post('/backup-documents/synced', [BackupDocumentController::class, 'synced']);
    });
});

// Die fachliche API: gesperrt, solange die Datenbank der Firma ersetzt oder aktualisiert wird. Die Sperre steht vor der
// Anmeldung, weil währenddessen auch die Benutzertabelle fehlen kann.
Route::middleware(['no-maintenance', 'auth:sanctum', 'account.ok'])->group(function () {
    // Kacheln der Startseite: jede mit eigener Rollenprüfung.
    Route::get('/dashboard/setup', [DashboardController::class, 'setup'])->middleware('role:admin');
    Route::get('/dashboard/recent-customers', [DashboardController::class, 'recentCustomers'])
        ->middleware('role:admin,disponent,buchhaltung');

    // Einstellungen: Admin, Disponent und Buchhaltung dürfen lesen, nur der Admin darf ändern.
    // Fahrer sehen sie nicht (Bankdaten, Steuernummer). Name, Farbe und Logo kommen für alle
    // über die öffentliche /branding-Schnittstelle.
    Route::middleware('role:admin,disponent,buchhaltung')->group(function () {
        Route::get('/settings/company', [SettingsController::class, 'company']);
        Route::get('/settings/tax-rates', [SettingsController::class, 'taxRates']);
        Route::get('/settings/number-ranges', [SettingsController::class, 'numberRanges']);
    });

    // Kunden: Admin, Disponent und Buchhaltung. Fahrer haben keinen Zugriff.
    // Feste Pfade (duplicates, types) müssen VOR /customers/{customer} stehen.
    Route::middleware('role:admin,disponent,buchhaltung')->prefix('customers')->group(function () {
        Route::get('/', [CustomerController::class, 'index']);
        Route::post('/', [CustomerController::class, 'store']);
        Route::get('/duplicates', [CustomerController::class, 'duplicates']);
        Route::get('/types', [CustomerController::class, 'types']);
        Route::get('/{customer}', [CustomerController::class, 'show'])->withTrashed();
        Route::put('/{customer}', [CustomerController::class, 'update']);
        Route::delete('/{customer}', [CustomerController::class, 'destroy']);
        Route::get('/{customer}/export', [CustomerController::class, 'export'])->withTrashed();

        Route::post('/{customer}/contacts', [CustomerChildController::class, 'storeContact']);
        Route::put('/{customer}/contacts/{contact}', [CustomerChildController::class, 'updateContact']);
        Route::delete('/{customer}/contacts/{contact}', [CustomerChildController::class, 'destroyContact']);
        Route::post('/{customer}/addresses', [CustomerChildController::class, 'storeAddress']);
        Route::put('/{customer}/addresses/{address}', [CustomerChildController::class, 'updateAddress']);
        Route::delete('/{customer}/addresses/{address}', [CustomerChildController::class, 'destroyAddress']);
    });

    // Fuhrpark: Lesen für Admin, Disponent und Buchhaltung (Kostensatz), Ändern für Admin und Disponent.
    // Fahrer haben (noch) keinen Zugriff. Feste Pfade (options) stehen VOR /vehicles/{vehicle}.
    Route::middleware('role:admin,disponent,buchhaltung')->prefix('vehicles')->group(function () {
        Route::get('/', [VehicleController::class, 'index']);
        Route::get('/options', [VehicleController::class, 'options']);
        Route::get('/choices', [VehicleController::class, 'choices']);
        Route::get('/{vehicle}', [VehicleController::class, 'show'])->withTrashed();
    });
    Route::middleware('role:admin,disponent')->prefix('vehicles')->group(function () {
        Route::post('/', [VehicleController::class, 'store']);
        Route::put('/{vehicle}', [VehicleController::class, 'update']);
        Route::post('/{vehicle}/tachograph-read', [VehicleController::class, 'markTachographRead']);
        Route::delete('/{vehicle}', [VehicleController::class, 'destroy']);

        Route::post('/{vehicle}/blocks', [VehicleBlockController::class, 'store']);
        Route::put('/{vehicle}/blocks/{block}', [VehicleBlockController::class, 'update']);
        Route::delete('/{vehicle}/blocks/{block}', [VehicleBlockController::class, 'destroy']);
    });
    Route::get('/dashboard/vehicle-deadlines', [DashboardController::class, 'vehicleDeadlines'])
        ->middleware('role:admin,disponent');

    // Fahrer und Personal: Personendaten, deshalb nur Admin und Disponent (lesen und ändern). Buchhaltung und Fahrer
    // haben keinen Zugriff. Wiederherstellen archivierter Fahrer nur der Admin (siehe unten).
    Route::middleware('role:admin,disponent')->prefix('drivers')->group(function () {
        Route::get('/', [DriverController::class, 'index']);
        Route::post('/', [DriverController::class, 'store']);
        Route::get('/options', [DriverController::class, 'options']);
        Route::get('/choices', [DriverController::class, 'choices']);
        Route::get('/{driver}', [DriverController::class, 'show'])->withTrashed();
        Route::put('/{driver}', [DriverController::class, 'update']);
        Route::post('/{driver}/card-read', [DriverController::class, 'markCardRead']);
        Route::delete('/{driver}', [DriverController::class, 'destroy']);

        Route::post('/{driver}/absences', [DriverAbsenceController::class, 'store']);
        Route::put('/{driver}/absences/{absence}', [DriverAbsenceController::class, 'update']);
        Route::delete('/{driver}/absences/{absence}', [DriverAbsenceController::class, 'destroy']);
    });
    Route::get('/dashboard/driver-deadlines', [DashboardController::class, 'driverDeadlines'])
        ->middleware('role:admin,disponent');

    // Streckenplanung (Phase 5): Adresssuche und Tourberechnung über einen externen Routing-Dienst (Kontingent!),
    // deshalb begrenzt. Nur Admin und Disponent.
    // Die Ortssuche ist am knappsten (das Kontingent teilen sich alle Firmen): höchstens 30 je Minute und Benutzer.
    // Ein hängender Browser oder ein Skript kann so das gemeinsame Kontingent nicht leeren.
    // Preisfindung: Angebot (Entwurf) aus den Kennzahlen einer Tour. Preise lesen Admin, Disponent, Buchhaltung; ändern nur Admin.
    Route::post('/quotes/from-tour', [PricingController::class, 'quoteFromTour'])->middleware('role:admin,disponent');
    Route::get('/settings/pricing', [PricingController::class, 'show'])->middleware('role:admin,disponent,buchhaltung');
    Route::put('/settings/pricing', [PricingController::class, 'update'])->middleware('role:admin');

    // Tour-Archiv: lesen Admin, Disponent und Buchhaltung; speichern, ändern, löschen Admin und Disponent.
    Route::get('/trips', [TripController::class, 'index'])->middleware('role:admin,disponent,buchhaltung');
    Route::get('/trips/{trip}', [TripController::class, 'show'])->middleware('role:admin,disponent,buchhaltung');
    Route::middleware('role:admin,disponent')->group(function () {
        Route::post('/trips', [TripController::class, 'store']);
        Route::put('/trips/{trip}', [TripController::class, 'update']);
        Route::delete('/trips/{trip}', [TripController::class, 'destroy']);
    });

    // Reisen: lesen Admin, Disponent, Buchhaltung; planen (anlegen, Strecken, Angebot) Admin und Disponent. Eine Reise wird von Hand
    // geplant oder entsteht mit dem Kurzweg „Angebot erstellen“ aus der Streckenplanung.
    Route::get('/journeys', [JourneyController::class, 'index'])->middleware('role:admin,disponent,buchhaltung');
    Route::get('/journeys/{journey}', [JourneyController::class, 'show'])->middleware('role:admin,disponent,buchhaltung');
    Route::get('/journeys/{journey}/sections/{section}', [JourneyController::class, 'showSection'])->middleware('role:admin,disponent,buchhaltung');
    Route::get('/journeys/{journey}/quote-status', [JourneyController::class, 'quoteStatus'])->middleware('role:admin,disponent,buchhaltung');
    Route::put('/journeys/{journey}', [JourneyController::class, 'update'])->middleware('role:admin,disponent,buchhaltung');
    Route::middleware('role:admin,disponent')->group(function () {
        Route::post('/journeys', [JourneyController::class, 'store']);
        Route::delete('/journeys/{journey}', [JourneyController::class, 'destroy']);
        Route::put('/journeys/{journey}/sections/{section}', [JourneyController::class, 'updateSection']);
        Route::post('/journeys/{journey}/sections/{section}/copy', [JourneyController::class, 'copySection']);
        Route::delete('/journeys/{journey}/sections/{section}', [JourneyController::class, 'destroySection']);
        Route::post('/journeys/{journey}/rides', [RideController::class, 'store']);
        Route::put('/journeys/{journey}/rides/{section}', [RideController::class, 'update']);
        Route::post('/journeys/{journey}/quote', [JourneyController::class, 'quote']);
        Route::get('/journeys/{journey}/cancellation', [JourneyController::class, 'cancellation']);
        Route::post('/journeys/{journey}/cancel', [JourneyController::class, 'cancel']);
        Route::post('/journeys/{journey}/reactivate', [JourneyController::class, 'reactivate']);
    });

    // Fahrtaufträge: lesen Admin, Disponent, Buchhaltung; disponieren und ausgeben Admin und Disponent.
    // Sie entstehen mit der festgeschriebenen Auftragsbestätigung; nur regelmäßige Fahrten (Werksverkehr) werden hier angelegt.
    // Feste Pfade (todo, billing, board, availability, series) stehen VOR /trip-orders/{tripOrder}.
    Route::middleware('role:admin,disponent,buchhaltung')->group(function () {
        Route::get('/trip-orders/board', [TripOrderController::class, 'board']);
        Route::get('/trip-orders/billing', [RegularTripController::class, 'billing']);
        Route::post('/trip-orders/billing', [RegularTripController::class, 'invoice']);
    });
    Route::middleware('role:admin,disponent')->group(function () {
        Route::get('/trip-orders/availability', [TripOrderController::class, 'availability']);
        Route::post('/trip-orders/series', [RegularTripController::class, 'store']);
        Route::post('/trip-orders/{tripOrder}/drop', [RegularTripController::class, 'drop']);
    });
    Route::get('/trip-orders', [TripOrderController::class, 'index'])->middleware('role:admin,disponent,buchhaltung');
    Route::get('/trip-orders/{tripOrder}', [TripOrderController::class, 'show'])->middleware('role:admin,disponent,buchhaltung');
    Route::get('/trip-orders/{tripOrder}/pdf', [TripOrderController::class, 'pdf'])->middleware('role:admin,disponent,buchhaltung');
    // Rückerfassung: das Erfassungsblatt eintippen und die Fahrt abschließen; auch die Buchhaltung (sie braucht die Angaben).
    Route::middleware('role:admin,disponent,buchhaltung')->group(function () {
        Route::get('/trip-orders/{tripOrder}/report', [TripReportController::class, 'show']);
        Route::put('/trip-orders/{tripOrder}/report', [TripReportController::class, 'update']);
        Route::post('/trip-orders/{tripOrder}/report/complete', [TripReportController::class, 'complete']);
        Route::post('/trip-orders/{tripOrder}/report/reopen', [TripReportController::class, 'reopen']);
    });
    Route::middleware('role:admin,disponent')->group(function () {
        Route::put('/trip-orders/{tripOrder}', [TripOrderController::class, 'update']);
        // Strecken zu einem eigenen Fahrtauftrag machen und wieder zusammenlegen
        Route::get('/trip-orders/{tripOrder}/mail', [MailController::class, 'tripOrder']);
        Route::post('/trip-orders/{tripOrder}/mail', [MailController::class, 'sendTripOrder'])->middleware('throttle:30,1');
        Route::post('/trip-orders/{tripOrder}/issue', [TripOrderController::class, 'issue']);
        Route::post('/trip-orders/{tripOrder}/revoke', [TripOrderController::class, 'revoke']);
    });

    // Betriebshöfe: lesen Admin, Disponent und Buchhaltung, ändern nur Admin.
    Route::get('/depots', [DepotController::class, 'index'])->middleware('role:admin,disponent,buchhaltung');
    Route::middleware('role:admin')->group(function () {
        Route::post('/depots', [DepotController::class, 'store']);
        Route::put('/depots/{depot}', [DepotController::class, 'update']);
        Route::delete('/depots/{depot}', [DepotController::class, 'destroy']);
    });

    Route::middleware('role:admin,disponent')->group(function () {
        Route::get('/geocode', [RouteController::class, 'geocode'])->middleware('throttle:30,1');
        Route::post('/routes/calculate', [RouteController::class, 'calculate'])->middleware('throttle:60,1');
    });

    // Vorgänge: je Fahrt eine Zeile mit Belegen und Fahrtaufträgen (Ansicht unter „Belege“)
    Route::get('/processes', [ProcessController::class, 'index'])->middleware('role:admin,disponent,buchhaltung');
    // Startseite: die eine Arbeitsliste aus Fahrten und Belegen
    Route::get('/worklist', WorkListController::class)->middleware('role:admin,disponent,buchhaltung');

    // Belege (Phase 6): Entwürfe anlegen und bearbeiten dürfen Admin, Disponent und Buchhaltung.
    // Festschreiben (vergibt die Nummer, sperrt den Beleg) darf der Disponent bei Angebot und Auftragsbestätigung; Rechnungen,
    // Storno und Zahlungen nur Admin und Buchhaltung.
    // Feste Pfade (types) stehen VOR /documents/{document}.
    Route::middleware('role:admin,disponent,buchhaltung')->prefix('documents')->group(function () {
        Route::get('/', [DocumentController::class, 'index']);
        Route::get('/types', [DocumentController::class, 'types']);
        Route::get('/open-orders', [DocumentController::class, 'openOrders']);
        Route::post('/', [DocumentController::class, 'store']);
        Route::get('/{document}', [DocumentController::class, 'show']);
        Route::get('/{document}/pdf', [DocumentController::class, 'pdf']);
        Route::get('/{document}/einvoice', [DocumentController::class, 'einvoice']);
        Route::post('/{document}/einvoice', [DocumentController::class, 'createEInvoice']);
        Route::get('/{document}/zugferd', [DocumentController::class, 'zugferd']);
        Route::put('/{document}', [DocumentController::class, 'update']);
        Route::delete('/{document}', [DocumentController::class, 'destroy']);
        // Rechnungen nur Admin und Buchhaltung (geprüft im Controller)
        Route::post('/{document}/finalize', [DocumentController::class, 'finalize']);
        // Häkchen „an den Kunden verschickt“: Das Verschicken ist Büroarbeit, jede Rolle hier darf es bestätigen
        Route::put('/{document}/sent', [DocumentController::class, 'sent']);
        // Versandfenster: Vorschlag und Senden
        Route::get('/{document}/mail', [MailController::class, 'document']);
        Route::post('/{document}/mail', [MailController::class, 'sendDocument'])->middleware('throttle:30,1');
        Route::post('/{document}/restart', [DocumentController::class, 'restart'])->middleware('role:admin,disponent');
        Route::post('/{document}/convert', [DocumentController::class, 'convert']);
        Route::post('/{document}/trip-lines', [DocumentController::class, 'takeTripLine']);
        Route::get('/{document}/payments', [DocumentPaymentController::class, 'index']);
        // Kontakte zum Angebot: Reaktion des Kunden, Nachfassen, Wiedervorlage
        Route::get('/{document}/contacts', [ContactNoteController::class, 'index']);
        Route::post('/{document}/contacts', [ContactNoteController::class, 'store']);
    });
    // „Neue Fahrt“: Angebot oder Auftrag in einem Schritt (dieselben Rechte wie Angebot und Auftragsbestätigung)
    Route::post('/new-trip', NewTripController::class)->middleware('role:admin,disponent,buchhaltung');

    Route::middleware('role:admin,buchhaltung')->prefix('documents')->group(function () {
        Route::post('/{document}/cancel', [DocumentController::class, 'cancel']);
        // Zahlungseingang und Rückzahlung buchen, Buchung stornieren (nie löschen)
        Route::post('/{document}/payments', [DocumentPaymentController::class, 'store']);
        Route::post('/{document}/payments/{payment}/cancel', [DocumentPaymentController::class, 'cancel']);
    });

    // DSGVO-Löschung (unwiderruflich): Administrator und Buchhaltung.
    Route::post('/customers/{customer}/anonymize', [CustomerController::class, 'anonymize'])
        ->middleware('role:admin,buchhaltung');

    Route::middleware('role:admin')->group(function () {
        // Benutzerverwaltung. Benutzer werden gesperrt, nie gelöscht.
        Route::get('/users', [UserController::class, 'index']);
        Route::post('/users', [UserController::class, 'store']);
        Route::put('/users/{user}', [UserController::class, 'update']);
        Route::post('/users/{user}/reset-password', [UserController::class, 'resetPassword']);

        Route::post('/customers/{id}/restore', [CustomerController::class, 'restore']);
        Route::post('/vehicles/{id}/restore', [VehicleController::class, 'restore']);
        Route::post('/drivers/{id}/restore', [DriverController::class, 'restore']);

        Route::put('/settings/company', [SettingsController::class, 'updateCompany']);
        Route::post('/settings/logo', [SettingsController::class, 'uploadLogo']);
        Route::delete('/settings/logo', [SettingsController::class, 'deleteLogo']);
        Route::post('/settings/tax-rates', [SettingsController::class, 'storeTaxRate']);
        Route::put('/settings/tax-rates/{taxRate}', [SettingsController::class, 'updateTaxRate']);
        Route::put('/settings/number-ranges/{numberRange}', [SettingsController::class, 'updateNumberRange']);

        // Zugangsschlüssel der Firma zu externen Diensten (Rückfall: allgemeiner Schlüssel des Servers)
        Route::get('/settings/mail', [MailSettingsController::class, 'show']);
        Route::put('/settings/mail', [MailSettingsController::class, 'update']);
        Route::post('/settings/mail/test', [MailSettingsController::class, 'test'])->middleware('throttle:10,1');
        Route::get('/settings/services', [ServiceSettingsController::class, 'index']);
        Route::put('/settings/services/{service}', [ServiceSettingsController::class, 'update']);
        Route::delete('/settings/services/{service}', [ServiceSettingsController::class, 'destroy']);
        Route::post('/settings/services/{service}/test', [ServiceSettingsController::class, 'test'])->middleware('throttle:10,1');
    });
});
