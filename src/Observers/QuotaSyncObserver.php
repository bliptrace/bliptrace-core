<?php

declare(strict_types=1);

namespace Bliptrace\Core\Observers;

use Bliptrace\Core\Actions\SyncAccountQuota;
use Bliptrace\Core\Models\Account;
use Bliptrace\Core\Models\Entitlement;

/**
 * Keeps account_quotas in step with the account and its entitlement, so a plan change
 * reaches the ingest API within its key-cache TTL instead of at the next hourly sync.
 */
class QuotaSyncObserver
{
    public function saved(Account|Entitlement $model): void
    {
        $account = $model instanceof Account ? $model : $model->account()->first();

        if ($account instanceof Account) {
            app(SyncAccountQuota::class)($account);
        }
    }
}
