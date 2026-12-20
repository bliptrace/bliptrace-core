<?php

declare(strict_types=1);

namespace Bliptrace\Core\Ai;

/** What the model said about an issue. Stored on the issue as `ai_explanation`. */
final readonly class IssueExplanation
{
    public function __construct(
        public string $summary,
        public string $likelyCause,
        public string $suggestedFix,
        public string $model = '',
    ) {}

    /** @param  array<string,mixed>  $data */
    public static function fromArray(array $data): self
    {
        return new self(
            summary: (string) ($data['summary'] ?? ''),
            likelyCause: (string) ($data['likely_cause'] ?? ''),
            suggestedFix: (string) ($data['suggested_fix'] ?? ''),
            model: (string) ($data['model'] ?? ''),
        );
    }

    /** @return array{summary:string,likely_cause:string,suggested_fix:string,model:string} */
    public function toArray(): array
    {
        return [
            'summary' => $this->summary,
            'likely_cause' => $this->likelyCause,
            'suggested_fix' => $this->suggestedFix,
            'model' => $this->model,
        ];
    }
}
