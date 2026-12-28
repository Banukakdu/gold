<?php

namespace Tests\Feature\MainFundBranch;

use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\User;
use Illuminate\Testing\TestResponse;
use Tests\Feature\DoubleEntry\DoubleEntryTestCase;

/**
 * docs/specs/main-admin-fund-branch.md section 7 (AG-041a), on the controls setup (MAIN, KDY, GAL; capital
 * 1,000,000.00, opening allocations KDY 100,000.00 and GAL 50,000.00, so MAIN Bank 850,000.00; "today" 2026-11-18).
 * Users: MAIN-BA and MAIN-BA2 (Branch Admin copies in MAIN, with transfer.fund_branch), MAIN-ACC (Accountant in MAIN,
 * no key), KDY-BA (Branch Admin copy in KDY, with the key, member of KDY only), SA.
 */
abstract class MainFundBranchTestCase extends DoubleEntryTestCase
{
    public const DENIED = 'You do not have permission to send funds from Main to a branch (transfer.fund_branch). Ask a Super Admin.';

    protected User $mainBa;

    protected User $mainBa2;

    protected User $mainAccUser;

    protected User $kdyBa;

    protected function setUp(): void
    {
        parent::setUp();
        $this->mainBa = $this->userIn($this->main, 'Branch Admin');
        $this->mainBa2 = $this->userIn($this->main, 'Branch Admin');
        $this->mainAccUser = $this->userIn($this->main, 'Accountant');
        $this->kdyBa = $this->userIn($this->kdy, 'Branch Admin');
        $this->assertSame('850000.00', $this->bal($this->mainAcc));
    }

    /** POST /transfers MAIN Bank -> KDY Cash (AC 1 by default: MAIN-BA in MAIN, 50,000.00 today). */
    protected function topUp(string $amount = '50000.00', string $date = '2026-11-18', ?User $by = null, Branch|string|null $branch = null, ?Account $from = null, ?Account $to = null): TestResponse
    {
        return $this->as($by ?? $this->mainBa, $branch ?? $this->main)->postJson('/api/v1/transfers', [
            'from_account_id' => ($from ?? $this->mainAcc)->id, 'to_account_id' => ($to ?? $this->kdyCash)->id,
            'amount' => $amount, 'txn_date' => $date, 'note' => 'Top-up',
        ]);
    }

    /** POST /transfers KDY Cash -> $to by KDY-BA in KDY (section 6a). */
    protected function kdyTransfer(Account $to, string $amount, ?Account $from = null, Branch|string|null $branch = null): TestResponse
    {
        return $this->as($this->kdyBa, $branch ?? $this->kdy)->postJson('/api/v1/transfers', [
            'from_account_id' => ($from ?? $this->kdyCash)->id, 'to_account_id' => $to->id,
            'amount' => $amount, 'txn_date' => '2026-11-18', 'note' => 'Cash for the branch',
        ]);
    }

    protected function threshold(?string $value): void
    {
        $this->sa()->putJson('/api/v1/settings', ['transfer_approval_threshold' => $value])->assertOk();
    }

    /** Ledger, transactions, balances and audit rows: everything a refused request must leave unchanged. */
    protected function state(): array
    {
        return $this->snapshot() + ['audit' => AuditLog::count()];
    }

    /** A MAIN money account other than the main account. */
    protected function mainCash(): Account
    {
        $a = $this->sa()->postJson('/api/v1/accounts', ['branch_id' => $this->main->id, 'name' => 'Cash', 'type' => 'cash'])->assertCreated()->json();

        return Account::withoutGlobalScopes()->findOrFail($a['id']);
    }

    /** R3: the 4 lines of a top-up to KDY Cash, by account role: [account id, branch id, debit, credit]. */
    protected function assertTopUpLines(int $txnId, string $amount): void
    {
        $lines = $this->lines($txnId)->map(fn ($l) => [$l->account_id, $l->branch_id, $l->debit, $l->credit])->all();
        $this->assertEqualsCanonicalizing([
            [$this->bca($this->kdy)->id, $this->main->id, $amount, '0.00'],
            [$this->mainAcc->id, $this->main->id, '0.00', $amount],
            [$this->kdyCash->id, $this->kdy->id, $amount, '0.00'],
            [$this->ho($this->kdy)->id, $this->kdy->id, '0.00', $amount],
        ], $lines);
        $this->assertBalancedPerBranch($txnId);
    }
}
