<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Illuminate\Database\Eloquent\Model;

/** Ledger row for one inbound tracker webhook delivery (idempotency). */
class TrackerEvent extends Model
{
    public $timestamps = false;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }
}
