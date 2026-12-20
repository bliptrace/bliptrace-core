<?php

declare(strict_types=1);

namespace Bliptrace\Core\Exceptions;

use InvalidArgumentException;

/** A monitor URL that Bliptrace refuses to request (SSRF guard). */
class UnsafeUrlException extends InvalidArgumentException {}
