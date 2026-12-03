<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Contracts\EntitlementGate;
use Bliptrace\Core\Enums\EndpointType;
use Bliptrace\Core\Exceptions\EntitlementDeniedException;
use Bliptrace\Core\Models\Endpoint;
use Bliptrace\Core\Models\Project;

/**
 * Switch a project's api|mcp endpoint to a dedicated instance (spec §13.3): gate →
 * bind dedicated endpoint → re-issue ingest key. Requires the account entitlement.
 */
class SwitchEndpoint
{
    public function __construct(private readonly EntitlementGate $gate) {}

    public function __invoke(Project $project, string $kind, string $url): Endpoint
    {
        $capability = $kind === 'mcp' ? 'custom_mcp' : 'custom_api';
        if (! $this->gate->allows($project->account_id, $capability)) {
            throw new EntitlementDeniedException("Account is not entitled to {$capability}.");
        }

        $endpoint = Endpoint::create([
            'account_id' => $project->account_id,
            'kind' => $kind,
            'type' => EndpointType::Dedicated->value,
            'url' => $url,
        ]);

        $binding = $project->binding()->firstOrCreate([]);
        $binding->update([($kind === 'mcp' ? 'mcp_endpoint_id' : 'api_endpoint_id') => $endpoint->id]);

        // Re-issue the ingest key when re-pointing the project.
        (new IssueIngestKey)($project, "dedicated-{$kind}");

        return $endpoint;
    }
}
