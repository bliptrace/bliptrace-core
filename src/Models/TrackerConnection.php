<?php

declare(strict_types=1);

namespace Bliptrace\Core\Models;

use Bliptrace\Core\Concerns\HasDualKey;
use Bliptrace\Core\Enums\TrackerProvider;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A project's connection to GitHub Issues or Jira Cloud. Credentials and the webhook
 * secret are encrypted at rest and hidden from serialisation; the UI never shows
 * them back after saving.
 *
 * @property int $id
 * @property string $uuid
 * @property int $project_id
 * @property TrackerProvider $provider
 * @property array<string,mixed> $credentials
 * @property array<string,mixed> $settings
 * @property string $webhook_secret
 * @property bool $auto_create
 * @property array<string,mixed>|null $auto_create_filter
 * @property bool $enabled
 * @property CarbonInterface|null $last_error_at
 * @property string|null $last_error
 * @property-read Project $project
 */
class TrackerConnection extends Model
{
    use HasDualKey;

    protected $guarded = [];

    protected $hidden = ['credentials', 'webhook_secret'];

    protected function casts(): array
    {
        return [
            'provider' => TrackerProvider::class,
            'credentials' => 'encrypted:array',
            'settings' => 'array',
            'webhook_secret' => 'encrypted',
            'auto_create' => 'boolean',
            'auto_create_filter' => 'array',
            'enabled' => 'boolean',
            'last_error_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $connection): void {
            $connection->webhook_secret ??= Str::random(40);
        });
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function links(): HasMany
    {
        return $this->hasMany(TrackerLink::class);
    }

    public function setting(string $key): string
    {
        return trim((string) ($this->settings[$key] ?? ''));
    }

    public function credential(string $key): string
    {
        return (string) ($this->credentials[$key] ?? '');
    }
}
