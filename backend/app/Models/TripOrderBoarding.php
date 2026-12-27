<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Zu- oder Ausstieg ("zustieg" / "ausstieg") auf einer Strecke des Fahrtauftrags: Ort, Uhrzeit ("HH:MM") und, wenn bekannt, die Personenzahl; in Reihenfolge der Abholung. */
class TripOrderBoarding extends Model
{
    use HasUuids;

    protected $fillable = ['position', 'kind', 'place', 'time', 'passengers'];

    protected $hidden = ['trip_order_leg_id', 'created_at', 'updated_at'];

    public function leg(): BelongsTo
    {
        return $this->belongsTo(TripOrderLeg::class, 'trip_order_leg_id');
    }
}
