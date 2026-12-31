<?php

namespace App\Models;

use App\Enums\BlockType;
use App\Models\Concerns\Auditable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Zeitraum, in dem ein Bus nicht fahren kann. Gegenstück zur Abwesenheit eines Fahrers. */
class VehicleBlock extends Model
{
    use Auditable, HasUuids;

    protected $guarded = ['id', 'vehicle_id'];

    protected function casts(): array
    {
        return ['type' => BlockType::class, 'start_date' => 'date:Y-m-d', 'end_date' => 'date:Y-m-d'];
    }

    public function vehicle(): BelongsTo
    {
        return $this->belongsTo(Vehicle::class);
    }
}
