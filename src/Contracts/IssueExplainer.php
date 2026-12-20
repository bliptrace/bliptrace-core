<?php

declare(strict_types=1);

namespace Bliptrace\Core\Contracts;

use Bliptrace\Core\Ai\AiException;
use Bliptrace\Core\Ai\IssueExplanation;

/**
 * Explains an issue with a language model. Drivers only ever receive context that
 * has already been through the Scrubber (exception type and message, top frames,
 * release, environment, counts): never request bodies, headers, cookies or user data.
 */
interface IssueExplainer
{
    /**
     * @param  array<string,mixed>  $context  scrubbed issue context
     *
     * @throws AiException with a message safe to show a user
     */
    public function explain(array $context): IssueExplanation;
}
