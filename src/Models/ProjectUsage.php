<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Monthly event counters of one project, written by the Go ingest API.
 *
 * @property int $id
 * @property int $project_id
 * @property CarbonImmutable $period
 * @property int $accepted
 * @property int $dropped_quota
 * @property int $dropped_spike
 * @property int $ignored
 */
class ProjectUsage extends Model
{
    public const CREATED_AT = null;

    protected $table = 'project_usage';

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'accepted' => 'integer',
            'dropped_quota' => 'integer',
            'dropped_spike' => 'integer',
            'ignored' => 'integer',
        ];
    }

    /**
     * Stored as a bare Y-m-d date (as the Go API writes it and PostgreSQL's date type
     * holds it), so equality on period matches on every driver.
     *
     * @return Attribute<CarbonImmutable, CarbonInterface|string>
     */
    protected function period(): Attribute
    {
        return Attribute::make(
            get: fn (mixed $value): CarbonImmutable => CarbonImmutable::parse((string) $value)->startOfDay(),
            set: fn (CarbonInterface|string $value): string => CarbonImmutable::parse($value)->toDateString(),
        );
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
