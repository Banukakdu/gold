<?php

namespace Tests\Feature\MainFundBranch;

use App\Models\AuditLog;
use App\Models\LedgerEntry;
use App\Models\User;
use App\Notifications\InAppNotification as N;
use App\Services\TransferApprovals;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * docs/specs/main-admin-fund-branch.md ACs 8-10 and 26 (R5, accounting review MUST 1): a top-up by a non-Super-Admin
 * above the AG-051 threshold is held and decided by a Super Admin only; branch transfers keep Main's approvers.
 */
class ApprovalTest extends MainFundBranchTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->threshold('25000.00');
    }

    private function decide(string $action, int $id, User $by, $branch, array $body = [])
    {
        return $this->as($by, $branch)->postJson("/api/v1/transfer-approvals/{$id}/{$action}", $body);
    }

    /** AC 8: held; the requester and a MAIN approver cannot decide; a Super Admin approves; KDY requests unchanged. */
    public function test_ac8_held_top_up_is_approved_by_a_super_admin_only(): void
    {
        $balances = $this->snapshot()['balances'];
        $entries = LedgerEntry::count();
        $t = $this->topUp('30000.00')->assertCreated()->json();
        $this->assertSame(['pending', 'pending', 'fund_allocation'], [$t['status'], $t['approval_status'], $t['type']]);
        $this->assertSame($entries, LedgerEntry::count());
        $this->assertSame($balances, $this->snapshot()['balances']);

        // Accounting review MUST 1: the approval request goes to the Super Admins only.
        $recipients = DatabaseNotification::where('type', N::APPROVAL_REQUESTED)->get()
            ->filter(fn ($n) => (int) ($n->data['transaction_id'] ?? 0) === $t['id'])->pluck('notifiable_id')->map(fn ($v) => (int) $v)->values()->all();
        $this->assertSame([$this->admin->id], $recipients);

        $this->decide('approve', $t['id'], $this->mainBa, $this->main)->assertForbidden()
            ->assertJsonPath('message', 'You requested this top-up. A Super Admin must approve it.');
        $this->decide('approve', $t['id'], $this->mainBa2, $this->main)->assertForbidden()
            ->assertJsonPath('message', 'Top-ups above the threshold are approved by a Super Admin.');
        $this->decide('reject', $t['id'], $this->mainBa2, $this->main, ['comment' => 'Please split this top-up'])->assertForbidden()
            ->assertJsonPath('message', 'Top-ups above the threshold are approved by a Super Admin.');
        $this->assertSame(['pending', 'pending'], [$this->txn($t['id'])->status, $this->txn($t['id'])->approval_status]);

        // Listed for MAIN-BA2 without actions; the detail offers no approve button either.
        $row = collect($this->as($this->mainBa2, $this->main)->getJson('/api/v1/transfer-approvals')->assertOk()->json('to_approve.data'))->firstWhere('id', $t['id']);
        $this->assertNotNull($row);
        $this->assertFalse($row['can_approve']);
        // Review: the to_approve total / amount count only what MAIN-BA2 can decide; the Super Admin's include it.
        $this->assertSame([0, '0.00'], [$this->as($this->mainBa2, $this->main)->getJson('/api/v1/transfer-approvals')->json('to_approve.total'),
            $this->as($this->mainBa2, $this->main)->getJson('/api/v1/transfer-approvals')->json('to_approve.amount')]);
        $this->assertSame([1, '30000.00'], [$this->sa()->getJson('/api/v1/transfer-approvals')->json('to_approve.total'),
            $this->sa()->getJson('/api/v1/transfer-approvals')->json('to_approve.amount')]);
        $this->assertFalse($this->as($this->mainBa2, $this->main)->getJson("/api/v1/transactions/{$t['id']}")->assertOk()->json('can_approve'));
        $saRow = collect($this->sa()->getJson('/api/v1/transfer-approvals')->assertOk()->json('to_approve.data'))->firstWhere('id', $t['id']);
        $this->assertTrue($saRow['can_approve']);

        Carbon::setTestNow('2026-11-19 10:00:00');
        $p = $this->decide('approve', $t['id'], $this->admin, 'all')->assertOk()->json();
        $this->assertSame(['posted', 'approved'], [$p['status'], $p['approval_status']]);
        $this->assertSame('2026-11-19', $this->txn($t['id'])->txn_date->format('Y-m-d'));
        $this->assertTopUpLines($t['id'], '30000.00');
        $this->assertSame('820000.00', $this->bal($this->mainAcc));
        $events = AuditLog::where('auditable_id', $t['id'])->whereIn('event', ['transfer.approved', 'transaction.fund_allocation'])->orderBy('id')->pluck('event')->all();
        $this->assertSame(['transfer.approved', 'transaction.fund_allocation'], $events);

        // AG-051 unchanged: a KDY branch transfer above the threshold is approved by MAIN-BA2.
        $k = $this->kdyTransfer($this->galCash, '30000.00')->assertCreated()->json();
        $this->assertSame(['branch_transfer', 'pending'], [$k['type'], $k['status']]);
        $this->decide('approve', $k['id'], $this->mainBa2, $this->main)->assertOk();
        $this->assertSame('posted', $this->txn($k['id'])->status);
    }

    /** AC 8: the requester can still cancel; a pending top-up counts in the from-account's pending total (R14). */
    public function test_ac8_requester_cancels_and_pending_counts(): void
    {
        $t = $this->topUp('30000.00')->assertCreated()->json();
        $this->assertSame(3000000, app(TransferApprovals::class)->pendingFromAccount($this->mainAcc->id));
        $this->as($this->mainBa, $this->main)->postJson("/api/v1/transfer-approvals/{$t['id']}/cancel", [])->assertOk();
        $this->assertSame('cancelled', $this->txn($t['id'])->approval_status);
        $this->assertSame(0, app(TransferApprovals::class)->pendingFromAccount($this->mainAcc->id));
    }

    /** AC 9: the Super Admin is never held (audit flag), through /transfers or /allocations. */
    public function test_ac9_super_admin_is_never_held(): void
    {
        $t = $this->topUp('30000.00', by: $this->admin, branch: 'all')->assertCreated()->json();
        $this->assertSame('posted', $t['status']);
        $audit = AuditLog::where('event', 'transaction.fund_allocation')->where('auditable_id', $t['id'])->sole();
        $this->assertSame('not_required_super_admin', $audit->new_values['approval']);

        $a = $this->sa()->postJson('/api/v1/allocations', ['from_account_id' => $this->mainAcc->id, 'to_account_id' => $this->kdyCash->id,
            'amount' => '30000.00', 'txn_date' => '2026-11-18', 'kind' => 'top_up'])->assertCreated()->json();
        $this->assertSame(['fund_allocation', 'posted'], [$a['type'], $a['status']]);
    }

    /** AC 10: KDY's month locked on the approval date: plain lock message (no head-office text), still pending. */
    public function test_ac10_receiving_branch_lock_on_the_approval_date(): void
    {
        $t = $this->topUp('30000.00')->assertCreated()->json();
        $this->lock('2026-11', $this->kdy)->assertCreated();
        $before = $this->snapshot();
        $this->decide('approve', $t['id'], $this->admin, 'all')->assertStatus(422)->assertJsonPath('message', 'The period 2026-11 is locked.');
        $this->assertSame($before, $this->snapshot());
        $this->assertSame('pending', $this->txn($t['id'])->approval_status);

        // MAIN is the sender of a top-up, not the head-office side: MAIN's lock gives the plain message too.
        $this->unlock($this->activeLock('2026-11', $this->kdy))->assertOk();
        $this->lock('2026-11', $this->main)->assertCreated();
        $this->decide('approve', $t['id'], $this->admin, 'all')->assertStatus(422)->assertJsonPath('message', 'The period 2026-11 is locked.');
        $this->assertSame('pending', $this->txn($t['id'])->approval_status);
    }

    /** AC 26: KDY-BA's branch transfer above the threshold: held, approved by MAIN-BA2, not by KDY-BA. */
    public function test_ac26_kdy_branch_admin_transfer_is_approved_by_main(): void
    {
        $t = $this->kdyTransfer($this->galCash, '30000.00')->assertCreated()->json();
        $this->assertSame(['branch_transfer', 'pending'], [$t['type'], $t['status']]);
        $this->decide('approve', $t['id'], $this->kdyBa, $this->kdy)->assertForbidden()->assertJsonPath('message', 'Transfers are approved by Main.');
        $this->decide('approve', $t['id'], $this->mainBa2, $this->main)->assertOk();
        $this->assertSame('posted', $this->txn($t['id'])->status);
        $this->assertSame('70000.00', $this->bal($this->kdyCash));
        $this->assertSame('80000.00', $this->bal($this->galCash));
    }
}
