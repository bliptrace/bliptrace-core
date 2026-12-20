<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\TrackerProvider;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\TrackerConnection;

/**
 * Connect a project to GitHub, Jira or Linear, or update the connection. One connection per
 * provider per project. A blank credential keeps the stored one, so an admin can
 * edit settings without re-entering the token (which the UI never shows back).
 */
class SaveTrackerConnection
{
    public const SETTINGS = [
        'github' => ['owner', 'repo'],
        'jira' => ['site_url', 'project_key', 'issue_type'],
        'linear' => ['team_key'],
    ];

    public const CREDENTIALS = [
        'github' => ['token'],
        'jira' => ['email', 'api_token'],
        'linear' => ['api_key'],
    ];

    /**
     * @param  array<string,mixed>  $settings
     * @param  array<string,mixed>  $credentials
     * @param  array<string,mixed>|null  $autoCreateFilter  levels / environments / releases
     */
    public function __invoke(
        Project $project,
        TrackerProvider $provider,
        array $settings,
        array $credentials,
        bool $autoCreate = false,
        ?array $autoCreateFilter = null,
        bool $enabled = true,
    ): TrackerConnection {
        $connection = TrackerConnection::query()
            ->where('project_id', $project->id)
            ->where('provider', $provider->value)
            ->first() ?? new TrackerConnection(['project_id' => $project->id, 'provider' => $provider]);

        $cleanSettings = [];
        foreach (self::SETTINGS[$provider->value] as $key) {
            $cleanSettings[$key] = trim((string) ($settings[$key] ?? ''));
        }
        if ($provider === TrackerProvider::Jira) {
            $cleanSettings['site_url'] = rtrim($cleanSettings['site_url'], '/');
            $cleanSettings['project_key'] = strtoupper($cleanSettings['project_key']);
        }
        if ($provider === TrackerProvider::Linear) {
            $cleanSettings['team_key'] = strtoupper($cleanSettings['team_key']);
        }

        $stored = $connection->exists ? (array) $connection->credentials : [];
        $cleanCredentials = [];
        foreach (self::CREDENTIALS[$provider->value] as $key) {
            $given = trim((string) ($credentials[$key] ?? ''));
            $cleanCredentials[$key] = $given !== '' ? $given : (string) ($stored[$key] ?? '');
        }

        $connection->fill([
            'settings' => $cleanSettings,
            'credentials' => $cleanCredentials,
            'auto_create' => $autoCreate,
            'auto_create_filter' => $autoCreateFilter,
            'enabled' => $enabled,
        ])->save();

        return $connection;
    }
}
