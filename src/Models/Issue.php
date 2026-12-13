<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\IssueStatus;
use Bliptrace\Core\Enums\Level;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property string $fingerprint
 * @property string $type
 * @property string|null $message
 * @property string|null $culprit
 * @property Level|null $level
 * @property IssueStatus $status
 * @property string|null $environment
 * @property string|null $release
 * @property int|null $assignee_user_id
 * @property int $occurrences_count
 * @property Carbon|null $first_seen_at
 * @property Carbon|null $last_seen_at
 * @property Carbon|null $resolved_at
 * @property Carbon|null $regressed_at
 * @property-read Project $project
 */
class Issue extends Model implements Auditable
{
    use AuditableTrait;
    use HasDualKey;

    protected $guarded = [];

    /** Only audit the fields that matter for triage history. */
    protected array $auditInclude = ['status', 'assignee_user_id', 'level'];

    /** Transient flag set by IssueStore when a resolved issue reoccurs. Not persisted. */
    public bool $justRegressed = false;

    protected function casts(): array
    {
        return [
            'level' => Level::class,
            'status' => IssueStatus::class,
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'resolved_at' => 'datetime',
            'regressed_at' => 'datetime',
            'occurrences_count' => 'integer',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function supportLinks(): HasMany
    {
        return $this->hasMany(SupportLink::class);
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }
}
