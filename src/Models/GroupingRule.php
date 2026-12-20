<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\GroupingAction;
use Bliptrace\Core\Enums\GroupingMatch;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * A per-project rule that overrides the default fingerprint. Rules run in position
 * order and the first enabled match wins, in the Go ingest API and in core alike.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property int $position
 * @property string $name
 * @property GroupingMatch $match_field
 * @property string|null $match_tag
 * @property string $pattern
 * @property GroupingAction $action
 * @property string|null $group_as
 * @property string|null $split_by
 * @property bool $enabled
 */
class GroupingRule extends Model implements Auditable
{
    use AuditableTrait;
    use HasDualKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'match_field' => GroupingMatch::class,
            'action' => GroupingAction::class,
            'position' => 'integer',
            'enabled' => 'boolean',
        ];
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }
}
