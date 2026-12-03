<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Contracts\ReportGenerator;
use Bliptrace\Core\Enums\ReportType;
use Bliptrace\Core\Models\Project;
use Bliptrace\Core\Models\Report;

/** Generate a report artifact and record it (spec §16, §18). */
class GenerateReport
{
    public function __construct(private readonly ReportGenerator $generator) {}

    public function __invoke(Project $project, ReportType $type, array $options = []): Report
    {
        $path = $this->generator->generate($project->id, $type, $options);

        return $project->reports()->create([
            'type' => $type->value,
            'path' => $path,
            'generated_at' => now(),
        ]);
    }
}
