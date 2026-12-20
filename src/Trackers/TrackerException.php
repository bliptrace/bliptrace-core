<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

use RuntimeException;

/** A tracker call failed; the message is safe to show the project's admins (no secrets). */
class TrackerException extends RuntimeException {}
