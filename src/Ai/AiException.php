<?php

declare(strict_types=1);

namespace Bliptrace\Core\Ai;

use RuntimeException;

/** An AI explanation could not be made. The message is safe to show a user. */
class AiException extends RuntimeException {}
