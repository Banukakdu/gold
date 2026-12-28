<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * AG-041a accounting review SHOULD 5 (docs/specs/main-admin-fund-branch.md R8a): a top-up (fund_allocation) requested
 * or posted by a user who is not a Super Admin was committed, directly or on approval of a held request. Dispatched
 * after commit. App\Listeners\SendInAppNotifications tells every active Super Admin (except the actor).
 */
class TopUpPosted
{
    use Dispatchable;

    /** @param  int|null  $userId  who posted it (the approver for a held request); never notified (AG-094 R2) */
    public function __construct(
        public readonly int $transactionId,
        public readonly ?int $userId = null,
    ) {}
}
