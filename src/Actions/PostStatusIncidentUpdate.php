<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\StatusIncidentStatus;
use Bliptrace\Core\Models\StatusIncident;
use Bliptrace\Core\Models\StatusIncidentUpdate;
use InvalidArgumentException;

/**
 * Add an update to an incident and move it to that stage. Resolved closes the
 * incident; any other stage reopens a resolved one.
 */
class PostStatusIncidentUpdate
{
    /** @throws InvalidArgumentException */
    public function __invoke(StatusIncident $incident, StatusIncidentStatus $status, string $message): StatusIncidentUpdate
    {
        $message = trim($message);

        if ($message === '' || mb_strlen($message) > StatusIncident::MAX_MESSAGE) {
            throw new InvalidArgumentException('An update needs a message of 1 to '.StatusIncident::MAX_MESSAGE.' characters.');
        }

        $update = $incident->updates()->create(['status' => $status, 'message' => $message]);

        $incident->forceFill([
            'status' => $status,
            'resolved_at' => $status === StatusIncidentStatus::Resolved ? ($incident->resolved_at ?? now()) : null,
        ])->save();

        return $update;
    }
}
