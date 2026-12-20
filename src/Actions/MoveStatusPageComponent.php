<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\StatusPageComponent;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Move a component one place up or down on its page. */
class MoveStatusPageComponent
{
    /** @throws InvalidArgumentException for a direction other than up or down */
    public function __invoke(StatusPageComponent $component, string $direction): void
    {
        if (! in_array($direction, ['up', 'down'], true)) {
            throw new InvalidArgumentException('The direction must be up or down.');
        }

        DB::transaction(function () use ($component, $direction): void {
            $ordered = $component->statusPage->components()->lockForUpdate()->get()->values();
            $index = $ordered->search(fn (StatusPageComponent $c): bool => $c->id === $component->id);
            $swap = $direction === 'up' ? $index - 1 : $index + 1;

            if ($index === false || $swap < 0 || $swap >= $ordered->count()) {
                return;
            }

            $items = $ordered->all();
            [$items[$index], $items[$swap]] = [$items[$swap], $items[$index]];

            foreach (array_values($items) as $position => $item) {
                if ($item->sort_order !== $position + 1) {
                    $item->forceFill(['sort_order' => $position + 1])->save();
                }
            }
        });
    }
}
