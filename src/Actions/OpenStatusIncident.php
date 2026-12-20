<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Enums\StatusIncidentStatus;
use Bliptrace\Core\Enums\StatusLevel;
use Bliptrace\Core\Models\StatusIncident;
use Bliptrace\Core\Models\StatusPage;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Post a new incident on a status page, with its first update. */
class OpenStatusIncident
{
    public function __construct(private readonly PostStatusIncidentUpdate $postUpdate) {}

    /** @throws InvalidArgumentException */
    public function __invoke(
        StatusPage $page,
        string $title,
        StatusLevel $impact,
        string $message,
        StatusIncidentStatus $status = StatusIncidentStatus::Investigating,
    ): StatusIncident {
        $title = trim($title);

        if ($title === '' || mb_strlen($title) > StatusIncident::MAX_TITLE) {
            throw new InvalidArgumentException('An incident needs a title of 1 to '.StatusIncident::MAX_TITLE.' characters.');
        }

        if (! in_array($impact, StatusLevel::impacts(), true)) {
            throw new InvalidArgumentException('The impact must be degraded performance or outage.');
        }

        return DB::transaction(function () use ($page, $title, $impact, $message, $status): StatusIncident {
            $incident = $page->incidents()->create([
                'title' => $title,
                'impact' => $impact,
                'status' => $status,
            ]);

            ($this->postUpdate)($incident, $status, $message);

            return $incident->refresh();
        });
    }
}
