<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\StatusPageComponent;

/** Take a component off its status page; the monitor itself is untouched. */
class RemoveStatusPageComponent
{
    public function __invoke(StatusPageComponent $component): void
    {
        $component->delete();
    }
}
