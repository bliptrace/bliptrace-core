<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A note a team member left on an issue. user_id is the host app's user id.
 *
 * @property int $id
 * @property string $uuid
 * @property int $issue_id
 * @property int|null $user_id
 * @property string $body
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Issue $issue
 */
class IssueComment extends Model
{
    use HasDualKey;
    use SoftDeletes;

    protected $guarded = [];

    public function issue(): BelongsTo
    {
        return $this->belongsTo(Issue::class);
    }
}
