<?php

namespace Tests\Feature\MainFundBranch;

use App\Models\AuditLog;
use App\Models\LedgerEntry;
use App\Models\Transaction;
use Tests\Feature\YearEnd\YearEndTestCase;

/** docs/specs/main-admin-fund-branch.md AC 7 (closed year, R4) on the Y-dataset ("today" 2027-04-10). */
class ClosedYearTest extends YearEndTestCase
{
    public function test_ac7_no_top_up_in_a_closed_year(): void
    {
        $mainBa = $this->userIn($this->main, 'Branch Admin');
        $post = fn (string $date) => $this->as($mainBa, $this->main)->postJson('/api/v1/transfers', ['from_account_id' => $this->mainBank->id,
            'to_account_id' => $this->acc($this->kdy, 'Cash')->id, 'amount' => '1000.00', 'txn_date' => $date, 'note' => 'Top-up']);
        $this->assertSame('fund_allocation', $post('2027-03-10')->assertCreated()->json('type'));
        $this->closeY();

        $state = fn () => [Transaction::withoutGlobalScopes()->count(), LedgerEntry::withoutGlobalScopes()->count(), AuditLog::count()];
        $before = $state();
        $post('2027-03-20')->assertStatus(422)->assertJsonPath('message', 'FY 2026-27 is closed.');
        $this->assertSame($before, $state());
    }
}
