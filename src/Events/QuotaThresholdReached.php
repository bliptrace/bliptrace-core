<?php

declare(strict_types=1);

namespace Bliptrace\Core\Events;

use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Quota\AccountUsage;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * An account crossed a quota warning threshold this month (once per threshold per
 * month). Core does not know user e-mail addresses: the host app listens and tells
 * the account's owners.
 */
class QuotaThresholdReached
{
    use Dispatchable;

    public function __construct(
        public readonly Account $account,
        public readonly int $percent,
        public readonly AccountUsage $usage,
    ) {}
}
