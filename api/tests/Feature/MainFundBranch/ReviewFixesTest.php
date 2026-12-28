<?php

namespace Tests\Feature\MainFundBranch;

use App\Models\Role;
use App\Models\User;
use App\Notifications\InAppNotification as N;
use App\Notifications\TransferApprovalRequestedMail;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Carbon;

/**
 * docs/specs/main-admin-fund-branch.md review fixes: accounting review SHOULD 5 (AC 30, Super Admins are told of a
 * top-up by anyone else), the top-up approval email re-check (AC 31) and R11 (AC 32, removing the key from the role).
 */
class ReviewFixesTest extends MainFundBranchTestCase
{
    private User $sa2;

    private User $saInactive;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sa2 = User::factory()->create(['status' => 'active', 'is_super_admin' => true]);
        $this->saInactive = User::factory()->create(['status' => 'inactive', 'is_super_admin' => true]);
    }

    /** @return int[] recipients of transfer.top_up_posted rows about $txnId */
    private function topUpRecipients(int $txnId): array
    {
        return DatabaseNotification::where('type', N::TOP_UP_POSTED)->get()
            ->filter(fn ($n) => (int) ($n->data['transaction_id'] ?? 0) === $txnId)
            ->pluck('notifiable_id')->map(fn ($v) => (int) $v)->sort()->values()->all();
    }

    /** AC 30: a MAIN-BA top-up: one row per active Super Admin, tagged MAIN, linking the transaction. */
    public function test_ac30_super_admins_are_told_of_a_main_admin_top_up(): void
    {
        $t = $this->topUp()->assertCreated()->json();

        $this->assertSame([$this->admin->id, $this->sa2->id], $this->topUpRecipients($t['id']));
        $n = DatabaseNotification::where('type', N::TOP_UP_POSTED)->where('notifiable_id', $this->admin->id)->sole();
        $this->assertSame("Top-up {$t['ref_no']} of 50,000.00 to KDY posted by {$this->mainBa->name}.", $n->data['title']);
        $this->assertSame([$this->main->id, 'MAIN', "/transactions/{$t['id']}"], [$n->data['branch_id'], $n->data['branch_code'], $n->data['url']]);
        $this->assertNull($n->read_at);
        // Nobody else is told (the poster, MAIN-BA2, KDY users).
        $this->assertSame(2, DatabaseNotification::where('type', N::TOP_UP_POSTED)->count());
    }

    /** AC 30: none when a Super Admin posts, through /transfers or /allocations. */
    public function test_ac30_no_notification_when_a_super_admin_posts(): void
    {
        $this->topUp('10000.00', by: $this->admin, branch: 'all')->assertCreated();
        $this->sa()->postJson('/api/v1/allocations', ['from_account_id' => $this->mainAcc->id, 'to_account_id' => $this->kdyCash->id,
            'amount' => '10000.00', 'txn_date' => '2026-11-18', 'kind' => 'top_up'])->assertCreated();

        $this->assertSame(0, DatabaseNotification::where('type', N::TOP_UP_POSTED)->count());
    }

    /** AC 30: a held top-up: nothing while pending; on approval the other active Super Admins are told (not the approver). */
    public function test_ac30_held_top_up_is_notified_on_approval(): void
    {
        $this->threshold('25000.00');
        $t = $this->topUp('30000.00')->assertCreated()->json();
        $this->assertSame([], $this->topUpRecipients($t['id']));

        Carbon::setTestNow('2026-11-19 10:00:00');
        $this->as($this->admin, 'all')->postJson("/api/v1/transfer-approvals/{$t['id']}/approve", [])->assertOk();

        $this->assertSame([$this->sa2->id], $this->topUpRecipients($t['id']));
        $n = DatabaseNotification::where('type', N::TOP_UP_POSTED)->sole();
        $this->assertStringContainsString("approved by {$this->admin->name}", $n->data['body']);
    }

    /** AC 31: the queued approval email for a top-up is dropped for a MAIN approver who is not a Super Admin. */
    public function test_ac31_top_up_approval_email_is_not_sent_to_a_main_approver(): void
    {
        $this->threshold('25000.00');
        $t = $this->topUp('30000.00')->assertCreated()->json();
        $mail = new TransferApprovalRequestedMail($t['id'], 'n-1');

        $this->assertContains('transfer.approve', $this->mainBa2->permissionKeysIn($this->main->id));
        $this->assertFalse($mail->shouldSend($this->mainBa2, 'mail'));
        $this->assertTrue($mail->shouldSend($this->admin, 'mail'));
    }

    /** AC 32 (R11): removing the key from the MAIN role makes the next POST /transfers MAIN -> branch a 403. */
    public function test_ac32_removing_the_key_from_the_role_takes_effect_on_the_next_request(): void
    {
        $this->topUp('1000.00')->assertCreated();

        $role = Role::where('branch_id', $this->main->id)->where('name', 'Branch Admin')->sole();
        $keys = array_values(array_diff($role->permissionKeys(), ['transfer.fund_branch']));
        $this->asAdmin($this->main->id)->putJson("/api/v1/roles/{$role->id}", ['permissions' => $keys])->assertOk();

        $before = $this->state();
        $this->topUp('1000.00')->assertForbidden()->assertJsonPath('message', self::DENIED);
        $this->assertSame($before, $this->state());
    }
}
