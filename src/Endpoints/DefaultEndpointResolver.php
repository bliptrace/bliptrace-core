<?php

declare(strict_types=1);

namespace Bliptrace\Core\Endpoints;

use Bliptrace\Core\Contracts\EndpointResolver;
use Bliptrace\Core\Enums\EndpointType;
use Bliptrace\Core\Models\Project;

/**
 * Resolves the endpoint URL a project uses for a given kind (api|mcp): the bound
 * dedicated endpoint when present, otherwise the shared default (spec §13).
 */
class DefaultEndpointResolver implements EndpointResolver
{
    public function resolve(int $projectId, string $kind): string
    {
        $project = Project::with('binding.apiEndpoint', 'binding.mcpEndpoint')->findOrFail($projectId);
        $binding = $project->binding;

        $endpoint = $kind === 'mcp' ? $binding?->mcpEndpoint : $binding?->apiEndpoint;

        if ($endpoint && $endpoint->type === EndpointType::Dedicated) {
            return $endpoint->url;
        }

        return (string) config("bliptrace.endpoints.{$kind}");
    }
}
