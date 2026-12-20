<?php

declare(strict_types=1);

namespace Bliptrace\Core\Trackers;

use RuntimeException;

/** An inbound tracker webhook failed its HMAC check; nothing was read or changed. */
class InvalidWebhookSignature extends RuntimeException {}
