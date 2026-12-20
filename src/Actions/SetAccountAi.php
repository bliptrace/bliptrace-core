<?php

declare(strict_types=1);

namespace Bliptrace\Core\Actions;

use Bliptrace\Core\Models\Account;

/**
 * Turn AI explanations on or off for an account. Turning on records when and by
 * which app user; turning off clears it. The app decides who may call this (owner).
 */
class SetAccountAi
{
    public function __invoke(Account $account, bool $enabled, ?int $userId = null): Account
    {
        $account->forceFill([
            'ai_enabled_at' => $enabled ? ($account->ai_enabled_at ?? now()) : null,
            'ai_enabled_by' => $enabled ? ($account->ai_enabled_by ?? $userId) : null,
        ])->save();

        return $account;
    }
}
