<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\StatusPage;

/** Delete a status page with its components and incidents; its address becomes free. */
class DeleteStatusPage
{
    public function __invoke(StatusPage $page): void
    {
        $page->delete();
    }
}
