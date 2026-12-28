<?php

namespace Tests\Feature\MainFundBranch;

use App\Models\AuditLog;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\PermissionSeeder;

/** docs/specs/main-admin-fund-branch.md ACs 1-7, 11-13 (R1-R4, R6-R8). */
class PostingAndAccessTest extends MainFundBranchTestCase
{
    /** AC 1: MAIN-BA posts a top-up: fund_allocation, MAIN-ALC ref, the 4 lines of R3, balances, one audit row. */
    public function test_ac1_main_branch_admin_posts_a_top_up(): void
    {
        $t = $this->topUp()->assertCreated()->json();

        $this->assertSame(['fund_allocation', 'posted', $this->main->id, $this->kdy->id], [$t['type'], $t['status'], $t['branch_id'], $t['related_branch_id']]);
        $this->assertMatchesRegularExpression('/^MAIN-ALC-\d{4}-\d{6}$/', $t['ref_no']);
        $this->assertTopUpLines($t['id'], '50000.00');
        $this->assertSame('800000.00', $this->bal($this->mainAcc));
        $this->assertSame('150000.00', $this->bal($this->kdyCash));

        $audit = AuditLog::where('event', 'transaction.fund_allocation')->where('auditable_id', $t['id'])->sole();
        $this->assertSame([$this->mainBa->id, $this->main->id], [(int) $audit->user_id, (int) $audit->branch_id]);
    }

    /** AC 2: MAIN-ACC (transfer.create, no key) is refused with the G4 text; nothing written; internal still works. */
    public function test_ac2_main_accountant_without_the_key_is_refused(): void
    {
        $mainCash = $this->mainCash();
        $before = $this->state();
        $this->topUp(by: $this->mainAccUser)->assertForbidden()->assertJsonPath('message', self::DENIED);
        $this->assertSame($before, $this->state());

        $int = $this->topUp('1000.00', by: $this->mainAccUser, to: $mainCash)->assertCreated()->json();
        $this->assertSame('internal_transfer', $int['type']);
    }

    /** AC 3 (accounting review MUST 2): KDY-BA in KDY cannot send from a MAIN account (branch scope, 404). */
    public function test_ac3_kdy_branch_admin_cannot_send_from_main(): void
    {
        $before = $this->state();
        $this->topUp(by: $this->kdyBa, branch: $this->kdy)->assertNotFound();
        $this->assertSame($before, $this->state());
    }

    /** AC 4: the key held in KDY counts for nothing while working in MAIN. */
    public function test_ac4_key_in_another_branch_does_not_count_in_main(): void
    {
        $u = $this->userIn($this->main, 'Accountant');
        $u->branches()->attach($this->kdy->id);
        setPermissionsTeamId($this->kdy->id);
        $u->assignRole($this->branchRole($this->kdy, 'Branch Admin'));
        $this->assertContains('transfer.fund_branch', $u->permissionKeysIn($this->kdy->id));
        $this->assertNotContains('transfer.fund_branch', $u->permissionKeysIn($this->main->id));

        $before = $this->state();
        $this->topUp(by: $u)->assertForbidden()->assertJsonPath('message', self::DENIED);
        $this->assertSame($before, $this->state());
    }

    /** AC 5: the Super Admin in All branches mode, unchanged. */
    public function test_ac5_super_admin_all_branches(): void
    {
        $t = $this->topUp('10000.00', by: $this->admin, branch: 'all')->assertCreated()->json();
        $this->assertSame(['fund_allocation', 'posted'], [$t['type'], $t['status']]);
        $this->assertTopUpLines($t['id'], '10000.00');
    }

    /** AC 6 (R4): the funds check always blocks. */
    public function test_ac6_insufficient_balance(): void
    {
        $before = $this->state();
        $this->topUp('850000.01')->assertStatus(422)
            ->assertJsonPath('message', "Insufficient balance in MAIN {$this->mainAcc->name} (available 850,000.00).");
        $this->assertSame($before, $this->state());
    }

    /** AC 7 (R4): the receiving branch's or MAIN's locked month refuses with the plain message (MAIN is the sender). */
    public function test_ac7_locked_month_of_either_branch(): void
    {
        $this->lock('2026-10', $this->kdy)->assertCreated();
        $before = $this->state();
        $this->topUp(date: '2026-10-15')->assertStatus(422)->assertJsonPath('message', 'The period 2026-10 is locked.');
        $this->assertSame($before, $this->state());

        $this->unlock($this->activeLock('2026-10', $this->kdy))->assertOk();
        $this->lock('2026-10', $this->main)->assertCreated();
        $before = $this->state();
        $this->topUp(date: '2026-10-15')->assertStatus(422)->assertJsonPath('message', 'The period 2026-10 is locked.');
        $this->assertSame($before, $this->state());
    }

    /** AC 11 (R6): with the receipt setting on, KDY confirms; MAIN-BA cannot confirm their own top-up. */
    public function test_ac11_receipt_by_the_receiving_branch(): void
    {
        $this->sa()->putJson('/api/v1/settings', ['transfer_receipt_required' => true])->assertOk();
        $t = $this->topUp()->assertCreated()->json();
        $this->assertSame('awaiting', $t['receipt_status']);

        foreach ([$this->main, $this->kdy] as $branch) {
            $status = $this->as($this->mainBa, $branch)->postJson("/api/v1/transactions/{$t['id']}/receipt", ['action' => 'received', 'received_on' => '2026-11-18'])->status();
            $this->assertContains($status, [403, 404]);
        }
        $this->assertSame('awaiting', $this->txn($t['id'])->receipt_status);

        $this->accKdy()->postJson("/api/v1/transactions/{$t['id']}/receipt", ['action' => 'received', 'received_on' => '2026-11-18'])->assertOk();
        $this->assertSame('received', $this->txn($t['id'])->receipt_status);
    }

    /** AC 12 (R7): only a Super Admin reverses a top-up. */
    public function test_ac12_reversal_stays_super_admin_only(): void
    {
        $t = $this->topUp()->assertCreated()->json();
        foreach ([$this->mainBa, $this->mainAccUser] as $u) {
            $before = $this->state();
            $this->as($u, $this->main)->postJson("/api/v1/transactions/{$t['id']}/reverse", ['reason' => 'Sent to the wrong branch'])
                ->assertForbidden()->assertJsonPath('message', 'Only a Super Admin can reverse this entry.');
            $this->assertSame($before, $this->state());
        }
        $this->assertSame('posted', $this->txn($t['id'])->status);

        $this->sa()->postJson("/api/v1/transactions/{$t['id']}/reverse", ['reason' => 'Sent to the wrong branch'])->assertCreated();
        $this->assertSame('reversed', $this->txn($t['id'])->status);
        $this->assertSame('850000.00', $this->bal($this->mainAcc));
    }

    /** AC 13: nobody grants the key without holding it; MAIN-BA may tick it on a MAIN role (audited). */
    public function test_ac13_granting_the_key(): void
    {
        $keys = [...PermissionSeeder::TEMPLATES['Accountant'], 'role.view', 'role.manage'];
        $manager = Role::create(['name' => 'Accountant manager', 'guard_name' => 'web', 'branch_id' => $this->main->id]);
        $manager->syncPermissions($keys);
        $u = User::factory()->create(['status' => 'active']);
        $u->branches()->attach($this->main->id);
        setPermissionsTeamId($this->main->id);
        $u->assignRole($manager);

        $clerk = Role::create(['name' => 'Main clerk', 'guard_name' => 'web', 'branch_id' => $this->main->id]);
        $clerk->syncPermissions(['transaction.view', 'transfer.create']);
        $before = $this->state();
        $this->as($u, $this->main)->putJson("/api/v1/roles/{$clerk->id}", ['permissions' => ['transaction.view', 'transfer.create', 'transfer.fund_branch']])
            ->assertForbidden()->assertJsonPath('message', 'You cannot grant permissions you do not have: transfer.fund_branch');
        $this->assertSame($before, $this->state());
        $this->assertNotContains('transfer.fund_branch', $clerk->fresh()->permissionKeys());

        $this->as($this->mainBa, $this->main)->putJson("/api/v1/roles/{$clerk->id}", ['permissions' => ['transaction.view', 'transfer.create', 'transfer.fund_branch']])
            ->assertOk();
        $this->assertContains('transfer.fund_branch', $clerk->fresh()->permissionKeys());
        $audit = AuditLog::where('event', 'role.updated')->where('auditable_id', $clerk->id)->sole();
        $this->assertContains('transfer.fund_branch', $audit->new_values['permissions']);
        $this->assertNotContains('transfer.fund_branch', $audit->old_values['permissions']);
    }
}
