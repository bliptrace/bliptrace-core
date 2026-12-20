<?php

declare(strict_types=1);

namespace Bliptrace\Core\Ai;

use Bliptrace\Core\Contracts\IssueExplainer;

/** In-memory explainer for tests: records the context it was given. */
class ArrayIssueExplainer implements IssueExplainer
{
    /** @var list<array<string,mixed>> */
    public array $calls = [];

    public ?string $failWith = null;

    public function __construct(
        public IssueExplanation $answer = new IssueExplanation('A summary.', 'A likely cause.', 'A suggested fix.', 'array'),
    ) {}

    public function explain(array $context): IssueExplanation
    {
        $this->calls[] = $context;

        if ($this->failWith !== null) {
            throw new AiException($this->failWith);
        }

        return $this->answer;
    }
}
