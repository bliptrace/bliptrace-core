<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property Carbon|null $ai_enabled_at when an owner opted in to AI explanations
 * @property int|null $ai_enabled_by
 */
class Account extends Model
{
    use HasDualKey;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['ai_enabled_at' => 'datetime', 'ai_enabled_by' => 'integer'];
    }

    public function entitlement(): HasOne
    {
        return $this->hasOne(Entitlement::class);
    }

    /** @return HasMany<Project, $this> */
    public function projects(): HasMany
    {
        return $this->hasMany(Project::class);
    }

    /** @return HasOne<AccountQuota, $this> */
    public function quota(): HasOne
    {
        return $this->hasOne(AccountQuota::class);
    }

    public function endpoints(): HasMany
    {
        return $this->hasMany(Endpoint::class);
    }
}
