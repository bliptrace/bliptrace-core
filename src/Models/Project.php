<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use OwenIt\Auditing\Auditable as AuditableTrait;
use OwenIt\Auditing\Contracts\Auditable;

/**
 * @property int $id
 * @property string $uuid
 * @property int $account_id
 * @property string $name
 */
class Project extends Model implements Auditable
{
    use AuditableTrait;
    use HasDualKey;
    use SoftDeletes;

    protected $guarded = [];

    /** @return BelongsTo<Account, $this> */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /** @return HasMany<IngestKey, $this> */
    public function ingestKeys(): HasMany
    {
        return $this->hasMany(IngestKey::class);
    }

    public function memberships(): HasMany
    {
        return $this->hasMany(Membership::class);
    }

    public function issues(): HasMany
    {
        return $this->hasMany(Issue::class);
    }

    public function trackerConnections(): HasMany
    {
        return $this->hasMany(TrackerConnection::class);
    }

    public function binding(): HasOne
    {
        return $this->hasOne(ProjectBinding::class);
    }

    public function supportLinks(): HasMany
    {
        return $this->hasMany(SupportLink::class);
    }

    public function reports(): HasMany
    {
        return $this->hasMany(Report::class);
    }

    public function alertRules(): HasMany
    {
        return $this->hasMany(AlertRule::class);
    }

    public function heartbeatMonitors(): HasMany
    {
        return $this->hasMany(HeartbeatMonitor::class);
    }

    /** @return HasMany<UptimeMonitor, $this> */
    public function uptimeMonitors(): HasMany
    {
        return $this->hasMany(UptimeMonitor::class);
    }

    /** @return HasMany<StatusPage, $this> */
    public function statusPages(): HasMany
    {
        return $this->hasMany(StatusPage::class);
    }

    /** @return HasMany<Deploy, $this> */
    public function deploys(): HasMany
    {
        return $this->hasMany(Deploy::class);
    }

    public function incidents(): HasMany
    {
        return $this->hasMany(Incident::class);
    }

    /** @return HasMany<GroupingRule, $this> */
    public function groupingRules(): HasMany
    {
        return $this->hasMany(GroupingRule::class)->orderBy('position')->orderBy('id');
    }

    /** @return HasMany<ProjectUsage, $this> */
    public function usage(): HasMany
    {
        return $this->hasMany(ProjectUsage::class);
    }

    /** @return HasMany<SourceMapFile, $this> */
    public function sourceMapFiles(): HasMany
    {
        return $this->hasMany(SourceMapFile::class);
    }
}
