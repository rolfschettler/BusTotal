<?php

use App\Models\NumberRange;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Fahrtauftrag: EINER je Bus und Reise, mit allen Strecken dieses Busses (trip_order_legs). Er entsteht mit der festgeschriebenen
        // Auftragsbestätigung. Eine regelmäßige Fahrt (Werksverkehr) hat keine Reise und genau eine Strecke.
        Schema::create('trip_orders', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('number', 30)->nullable()->unique();          // erst beim Ausgeben
            $table->string('status', 20)->default('entwurf');            // entwurf (Zu planen), disponiert (Geplant), ausgegeben, erledigt (Rückerfasst)

            $table->foreignUuid('journey_id')->nullable()->constrained('journeys')->restrictOnDelete();
            $table->foreignUuid('document_id')->nullable()->constrained('documents')->restrictOnDelete();
            $table->foreignUuid('customer_id')->nullable()->constrained('customers')->restrictOnDelete();

            $table->string('title', 150);
            $table->string('trip_kind', 20)->default('gelegenheit');
            $table->string('vehicle_type', 20)->nullable();              // Bedarf aus dem Angebot
            $table->unsignedSmallInteger('bus_no')->default(1);
            $table->decimal('unit_price', 12, 2)->nullable();            // netto je Fahrt, nur bei regelmäßigen Fahrten

            // Einteilung: eigenes Fahrzeug oder Fremdunternehmer
            $table->foreignUuid('vehicle_id')->nullable()->constrained('vehicles')->restrictOnDelete();
            $table->string('external_company', 150)->nullable();
            $table->string('external_plate', 30)->nullable();
            $table->foreignUuid('driver_id')->nullable()->constrained('drivers')->restrictOnDelete();
            $table->foreignUuid('driver2_id')->nullable()->constrained('drivers')->restrictOnDelete();

            // Vom ersten bis zum letzten Tag des Einsatzes, geführt aus den Strecken (TripOrder::syncSpan)
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('ends_at')->nullable();

            $table->string('passengers', 40)->nullable();                // Text: „20“ ebenso wie „ca. 20 Pers.“
            $table->text('driver_note')->nullable();
            $table->text('notes')->nullable();

            $table->boolean('collective_only')->default(false);
            $table->string('billing_status', 20)->default('offen');      // offen, abgerechnet
            $table->foreignUuid('billing_document_id')->nullable()->constrained('documents')->restrictOnDelete();

            $table->dateTime('issued_at')->nullable();
            $table->uuid('issued_by')->nullable();
            $table->dateTime('changed_at')->nullable();                  // nach dem Ausgeben geändert: neu ausdrucken
            $table->dateTime('cancelled_at')->nullable()->index();

            $table->string('actual_passengers', 40)->nullable();
            $table->text('report_notes')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->uuid('completed_by')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();

            $table->index(['status', 'date_to']);
            $table->index(['customer_id', 'billing_document_id', 'date_from'], 'trip_orders_open_regular_index');
        });

        Schema::create('trip_order_legs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_order_id')->constrained('trip_orders')->cascadeOnDelete();
            $table->foreignUuid('journey_section_id')->nullable()->constrained('journey_sections')->restrictOnDelete();
            // Wie am Auftrag; hier noch einmal, damit derselbe Bus auf derselben Strecke auch nach dem Abtrennen nur einmal vorkommt
            $table->string('vehicle_type', 20)->nullable();
            $table->unsignedSmallInteger('bus_no')->default(1);
            $table->unsignedSmallInteger('position');
            $table->string('title', 150);
            $table->json('route')->nullable();                           // Fahrtbeschreibung aus dem Beleg, ohne Preise
            // Beginnt und endet die Strecke am Betriebshof, oder steht der Bus am Ziel der Reise?
            $table->boolean('from_depot')->default(true);
            $table->boolean('to_depot')->default(true);
            $table->date('date_from')->nullable();
            $table->date('date_to')->nullable();
            $table->dateTime('starts_at')->nullable();
            $table->dateTime('staging_at')->nullable();
            $table->dateTime('departure_at')->nullable();
            $table->dateTime('ends_at')->nullable();
            $table->timestamps();

            $table->unique(['journey_section_id', 'vehicle_type', 'bus_no'], 'trip_order_legs_section_bus_unique');
            $table->index(['trip_order_id', 'position']);
        });

        // Zu- und Ausstiege unterwegs, von Hand erfasst
        Schema::create('trip_order_boardings', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('trip_order_leg_id')->constrained('trip_order_legs')->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('kind', 10)->default('zustieg');
            $table->string('place', 150);
            $table->string('time', 5)->nullable();
            $table->string('passengers', 40)->nullable();
            $table->timestamps();
            $table->unique(['trip_order_leg_id', 'position']);
        });

        // Rückerfassung. Zeiten und Kilometer je Strecke, alles andere für den ganzen Auftrag.
        $rows = function (string $name, callable $columns): void {
            Schema::create($name, function (Blueprint $table) use ($columns) {
                $table->uuid('id')->primary();
                $table->foreignUuid('trip_order_id')->constrained('trip_orders')->cascadeOnDelete();
                $table->unsignedSmallInteger('position');
                $columns($table);
                $table->timestamps();
                $table->index(['trip_order_id', 'position']);
            });
        };

        $rows('trip_order_times', function (Blueprint $table) {
            $table->foreignUuid('trip_order_leg_id')->constrained('trip_order_legs')->cascadeOnDelete();
            $table->string('event', 100);
            $table->date('date')->nullable();
            $table->string('place', 150)->nullable();
            $table->string('time', 5)->nullable();
            $table->unsignedInteger('km')->nullable();
            $table->string('leg', 20)->nullable();                       // Art der Strecke BIS zu dieser Zeile: betriebshof, befoerderung, leerfahrt
        });
        $rows('trip_order_borders', function (Blueprint $table) {
            $table->string('country', 60);
            $table->unsignedInteger('km_in')->nullable();
            $table->unsignedInteger('km_out')->nullable();
            $table->string('source', 20)->default('fahrer');
        });
        $rows('trip_order_extras', function (Blueprint $table) {
            $table->string('title', 150);
            $table->string('quantity', 40)->nullable();
            $table->string('place', 100)->nullable();
            $table->decimal('amount', 10, 2)->nullable();
            $table->string('payment', 10)->default('rechnung');
            $table->decimal('tax_rate', 5, 2)->default(0);
        });
        $rows('trip_order_costs', function (Blueprint $table) {
            $table->string('category', 20);
            $table->decimal('amount', 10, 2)->nullable();
            $table->string('receipt_no', 60)->nullable();
            $table->boolean('travel_service')->default(false);
            $table->boolean('charge_customer')->default(false);
        });

        // Neue Firmen bekommen den Nummernkreis aus dem SettingsSeeder
        if (NumberRange::query()->exists()) {
            NumberRange::firstOrCreate(['type' => 'fahrtauftrag'], [
                'label' => 'Fahrtauftrag', 'prefix' => 'FA', 'include_year' => true, 'padding' => 5, 'reset_yearly' => true, 'next_number' => 1,
            ]);
        }
    }

    public function down(): void
    {
        foreach (['trip_order_costs', 'trip_order_extras', 'trip_order_borders', 'trip_order_times', 'trip_order_boardings', 'trip_order_legs', 'trip_orders'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
