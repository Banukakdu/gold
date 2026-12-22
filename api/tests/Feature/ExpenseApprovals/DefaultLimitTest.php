<?php

namespace Tests\Feature\ExpenseApprovals;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Models\Setting;
use App\Models\Transaction;
use App\Models\User;
use App\Notifications\InAppNotification;
use App\Support\Settings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\TestResponse;

/**
 * docs/specs/expense-approval-default-limit.md section 7. On the AG-064 setup: KDY own limit 50,000.00 (as migrated),
 * GAL and MAIN on "Use company default", company default empty. GAL Cash topped up to 2,050,000.00 so a 1,000,000.00
 * expense has the funds. KDY Cashier ($csh), GAL Cashier ($galCsh), KDY Branch Admin ($kdyBa), GAL Branch Admin ($ba),
 * MAIN Branch Admin ($mainBa), Super Admin S1 ($admin). "Today" 2026-11-20 (the AG-064 test date).
 */
class DefaultLimitTest extends ExpenseApprovalTestCase
{
    private User $galCsh;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sa()->postJson('/api/v1/capital', ['account_id' => $this->mainAcc->id, 'amount' => '3000000.00', 'txn_date' => '2026-11-01'])->assertCreated();
        $this->sa()->postJson('/api/v1/allocations', ['from_account_id' => $this->mainAcc->id, 'to_account_id' => $this->galCash->id,
            'amount' => '2000000.00', 'txn_date' => '2026-11-01', 'kind' => 'top_up'])->assertCreated();
        $this->galCsh = $this->userIn($this->gal, 'Cashier');
    }

    private function setDefault(?string $value, ?User $by = null): TestResponse
    {
        return $this->as($by ?? $this->admin, 'all')->putJson('/api/v1/settings', ['expense_approval_default_threshold' => $value]);
    }

    private function mode(Branch $b, string $mode, ?string $own = null): TestResponse
    {
        return $this->sa()->putJson("/api/v1/branches/{$b->id}", ['expense_approval_mode' => $mode]
            + ($own !== null ? ['expense_approval_own_threshold' => $own] : []));
    }

    private function gal(string $amount, string $date = '2026-11-20', ?User $by = null): TestResponse
    {
        return $this->record($amount, $date, $by ?? $this->galCsh, null, $this->galCash);
    }

    private function branchRow(string $code, ?User $by = null, Branch|string $branch = 'all'): array
    {
        return collect($this->as($by ?? $this->admin, $branch)->getJson('/api/v1/branches')->assertOk()->json())->firstWhere('code', $code);
    }

    private function lastAudit(string $event): AuditLog
    {
        return AuditLog::where('event', $event)->orderByDesc('id')->firstOrFail();
    }

    private function txnAudit(int $id, string $event): ?AuditLog
    {
        return AuditLog::where('event', $event)->where('auditable_type', Transaction::class)->where('auditable_id', $id)->first();
    }

    private function alerts(User $u): int
    {
        return DB::table('notifications')->where('type', InAppNotification::EXPENSE_APPROVAL_LOOSENED)->where('notifiable_id', $u->id)->count();
    }

    public function test_ac1_branches_after_the_migration_and_get_settings(): void
    {
        $kdy = $this->branchRow('KDY');
        $this->assertSame(['own', '50000.00', '50000.00', 'branch'],
            [$kdy['expense_approval_mode'], $kdy['expense_approval_own_threshold'], $kdy['expense_approval_threshold'], $kdy['expense_approval_source']]);
        foreach (['GAL', 'MAIN'] as $code) {
            $b = $this->branchRow($code);
            $this->assertSame(['default', null, null, 'company_default'],
                [$b['expense_approval_mode'], $b['expense_approval_own_threshold'], $b['expense_approval_threshold'], $b['expense_approval_source']], $code);
            $this->assertArrayNotHasKey('expense_approval_threshold_cents', $b);
        }
        $this->sa()->getJson('/api/v1/settings')->assertOk()->assertJsonPath('expense_approval_default_threshold', null);
        $this->as($this->csh, $this->kdy)->getJson('/api/v1/settings/public')->assertOk()->assertJsonPath('expense_approval_default_threshold', null)
            ->assertJsonMissingPath('expense_approval_default_branches')->assertJsonMissingPath('expense_approval_default_warning');
    }

    public function test_ac2_deploy_keeps_the_behaviour(): void
    {
        $this->record('50000.01', '2026-11-20')->assertCreated()->assertJsonPath('status', 'pending');
        $this->gal('1000000.00')->assertCreated()->assertJsonPath('status', 'posted');
    }

    public function test_ac3_default_stored_in_cents_and_audited_once(): void
    {
        $count = AuditLog::where('event', 'settings.updated')->count();
        $this->setDefault('30000.00')->assertOk()->assertJsonPath('expense_approval_default_threshold', '30000.00');
        $this->assertSame('3000000', DB::table('settings')->where('key', 'expense_approval_default_threshold')->value('value'));
        $this->sa()->getJson('/api/v1/settings')->assertJsonPath('expense_approval_default_threshold', '30000.00');
        $this->assertSame($count + 1, AuditLog::where('event', 'settings.updated')->count());
        $row = $this->lastAudit('settings.updated');
        $this->assertSame(['expense_approval_default_threshold' => null], $row->old_values);
        $this->assertSame('30000.00', $row->new_values['expense_approval_default_threshold']);
        $this->assertNull($row->branch_id);

        $this->setDefault('30000')->assertOk();
        $this->assertSame($count + 1, AuditLog::where('event', 'settings.updated')->count());
        $this->sa()->getJson('/api/v1/settings')->assertJsonPath('last_changed.expense_approval_default_threshold.by.id', $this->admin->id);
    }

    public function test_ac4_a_branch_on_default_follows_it(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $id = $this->gal('30000.01')->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('approval_threshold', '30000.00')->json('id');
        $a = $this->txnAudit($id, 'expense.approval_requested');
        $this->assertSame('30000.00', $a->new_values['threshold']);
        $this->assertSame('company_default', $a->new_values['threshold_source']);
        $this->gal('30000.00')->assertCreated()->assertJsonPath('status', 'posted');

        // S5 (accounting review SHOULD 6): the detail says where the limit at request came from.
        $this->as($this->ba, $this->gal)->getJson("/api/v1/transactions/{$id}")->assertOk()->assertJsonPath('approval_threshold_source', 'company_default');
    }

    public function test_ac5_own_limit_ignores_the_default(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->record('40000.00', '2026-11-20')->assertCreated()->assertJsonPath('status', 'posted');
    }

    public function test_ac6_zero_holds_everything_and_empty_holds_nothing(): void
    {
        $this->setDefault('0')->assertOk();
        $this->gal('0.01')->assertCreated()->assertJsonPath('status', 'pending');
        $this->setDefault('')->assertOk()->assertJsonPath('expense_approval_default_threshold', null);
        $this->assertNull(DB::table('settings')->where('key', 'expense_approval_default_threshold')->value('value'));
        $this->gal('100000.00')->assertCreated()->assertJsonPath('status', 'posted');
    }

    public function test_ac7_invalid_default_is_refused_and_only_the_super_admin_sets_it(): void
    {
        $this->setDefault('10000.00')->assertOk();
        $count = AuditLog::count();
        foreach (['-1', '1.234', 'abc', [], '12345678901234'] as $bad) {
            $this->sa()->putJson('/api/v1/settings', ['expense_approval_default_threshold' => $bad])->assertStatus(422)
                ->assertJsonPath('errors.expense_approval_default_threshold.0', 'Enter an amount of 0 or more with up to 2 decimals, or leave it empty.');
        }
        $this->as($this->kdyBa, $this->kdy)->putJson('/api/v1/settings', ['expense_approval_default_threshold' => '1.00'])->assertForbidden();
        $this->assertSame('1000000', DB::table('settings')->where('key', 'expense_approval_default_threshold')->value('value'));
        $this->assertSame($count, AuditLog::count());
    }

    public function test_ac8_no_approval_needed_in_a_branch(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->mode($this->gal, 'none')->assertOk()->assertJsonPath('expense_approval_mode', 'none')
            ->assertJsonPath('expense_approval_threshold', null)->assertJsonPath('expense_approval_source', 'branch')
            ->assertJsonPath('expense_approval_warning', null);
        $this->gal('1000000.00')->assertCreated()->assertJsonPath('status', 'posted');
        $row = $this->lastAudit('branch.updated');
        $this->assertSame((int) $this->gal->id, (int) $row->branch_id);
        $this->assertSame(['expense_approval_mode' => 'default', 'expense_approval_own_threshold' => null, 'expense_approval_threshold' => '30000.00'],
            self::sorted($row->old_values));
        $this->assertSame(['expense_approval_mode' => 'none', 'expense_approval_own_threshold' => null, 'expense_approval_threshold' => null],
            self::sorted($row->new_values));
    }

    public function test_ac9_own_zero_holds_every_expense_while_others_follow_the_default(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->mode($this->kdy, 'own', '0')->assertOk()->assertJsonPath('expense_approval_threshold', '0.00');
        $this->record('0.01', '2026-11-20')->assertCreated()->assertJsonPath('status', 'pending');
        $this->gal('29000.00')->assertCreated()->assertJsonPath('status', 'posted');
        $this->gal('30000.01')->assertCreated()->assertJsonPath('status', 'pending');
    }

    public function test_ac10_back_to_the_company_default(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->mode($this->kdy, 'default')->assertOk()->assertJsonPath('expense_approval_own_threshold', null)
            ->assertJsonPath('expense_approval_threshold', '30000.00')->assertJsonPath('expense_approval_source', 'company_default');
        $this->assertNull(DB::table('branches')->where('id', $this->kdy->id)->value('expense_approval_threshold_cents'));
        $row = $this->lastAudit('branch.updated');
        $this->assertSame('50000.00', $row->old_values['expense_approval_own_threshold']);
        $this->assertNull($row->new_values['expense_approval_own_threshold']);
        $this->assertSame('30000.00', $row->new_values['expense_approval_threshold']);
    }

    public function test_ac11_branch_input_is_checked_and_refusals_write_nothing(): void
    {
        $before = [DB::table('branches')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), AuditLog::count()];
        $url = "/api/v1/branches/{$this->kdy->id}";
        $this->sa()->putJson($url, ['expense_approval_mode' => 'own'])->assertStatus(422)
            ->assertJsonPath('errors.expense_approval_own_threshold.0', "Enter the branch's own limit.");
        $this->sa()->putJson($url, ['expense_approval_mode' => 'own', 'expense_approval_own_threshold' => ''])->assertStatus(422)
            ->assertJsonPath('errors.expense_approval_own_threshold.0', "Enter the branch's own limit.");
        $this->sa()->putJson($url, ['expense_approval_mode' => 'none', 'expense_approval_own_threshold' => '100'])->assertStatus(422)
            ->assertJsonPath('errors.expense_approval_own_threshold.0', 'Only an own limit has an amount.');
        $this->sa()->putJson($url, ['expense_approval_mode' => 'x'])->assertStatus(422)
            ->assertJsonPath('errors.expense_approval_mode.0', 'Choose Use company default, Own limit or No approval needed.');
        $this->sa()->putJson($url, ['expense_approval_own_threshold' => '100'])->assertStatus(422)
            ->assertJsonPath('errors.expense_approval_mode.0', 'Choose Use company default, Own limit or No approval needed.');
        $this->sa()->putJson($url, ['expense_approval_threshold' => '100'])->assertStatus(422)
            ->assertJsonPath('errors.expense_approval_threshold.0', 'Send expense_approval_mode and expense_approval_own_threshold instead.');
        $this->sa()->putJson($url, ['expense_approval_mode' => 'own', 'expense_approval_own_threshold' => '1.234'])->assertStatus(422)
            ->assertJsonPath('errors.expense_approval_own_threshold.0', 'Enter an amount of 0 or more with up to 2 decimals.');
        $this->as($this->kdyBa, $this->kdy)->putJson($url, ['expense_approval_mode' => 'none'])->assertForbidden();
        $this->assertSame($before, [DB::table('branches')->orderBy('id')->get()->map(fn ($r) => (array) $r)->all(), AuditLog::count()]);
    }

    public function test_ac12_limit_changes_never_touch_a_pending_request(): void
    {
        $e1 = $this->e1();
        $this->mode($this->kdy, 'none')->assertOk();
        $this->mode($this->kdy, 'own', '100000.00')->assertOk();
        $this->mode($this->kdy, 'default')->assertOk();
        $this->setDefault('200000.00')->assertOk();
        $this->setDefault('')->assertOk();
        $e1->refresh();
        $this->assertSame(['pending', 'pending', '50000.00'], [$e1->status, $e1->approval_status, (string) $e1->approval_threshold]);
        $this->approve($e1->id)->assertOk()->assertJsonPath('status', 'posted');
    }

    public function test_ac13_same_day_total_uses_the_effective_limit(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->mode($this->kdy, 'default')->assertOk();
        $this->record('20000.00', '2026-11-20')->assertCreated()->assertJsonPath('status', 'posted');
        $this->record('20000.00', '2026-11-20')->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('hold_reason', 'same_day_total')
            ->assertJsonPath('approval_threshold', '30000.00');
    }

    public function test_ac14_below_the_limit_line_on_the_effective_limit_and_the_request_limit(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->gal('25000.00', '2026-11-18')->assertCreated()->assertJsonPath('status', 'posted');
        $id = $this->gal('35000.00', '2026-11-20')->assertCreated()->assertJsonPath('status', 'pending')->json('id');
        $row = fn () => collect($this->widget($this->ba, $this->gal)['to_approve']['data'])->firstWhere('id', $id);
        $this->assertSame(['count' => 1, 'amount' => '25000.00'], $row()['below_threshold_7d']);

        // SHOULD 3: with GAL on "No approval needed" the request's own approval_threshold (30,000.00) is used.
        $this->mode($this->gal, 'none')->assertOk();
        $this->assertSame(['count' => 1, 'amount' => '25000.00'], $row()['below_threshold_7d']);
        $this->assertNull($this->widget($this->ba, $this->gal)['threshold']);

        // ...and a current effective limit below the expense counts nothing.
        $this->mode($this->gal, 'own', '20000.00')->assertOk();
        $this->assertSame(['count' => 0, 'amount' => '0.00'], $row()['below_threshold_7d']);
    }

    public function test_ac15_super_admin_on_the_default_is_flagged(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $id = $this->record('40000.00', '2026-11-20', $this->admin, null, $this->galCash, $this->gal)->assertCreated()->assertJsonPath('status', 'posted')->json('id');
        $a = $this->txnAudit($id, 'transaction.expense');
        $this->assertSame('not_required_super_admin', $a->new_values['approval']);
        $this->assertSame('30000.00', $a->new_values['approval_limit']);
        $this->assertSame('company_default', $a->new_values['approval_limit_source']);
    }

    public function test_ac16_company_default_warning(): void
    {
        $this->ba->update(['status' => 'inactive']); // GAL has no approver now
        $this->setDefault('30000.00')->assertOk()
            ->assertJsonPath('expense_approval_default_warning', 'Only the Super Admin can approve expenses above the company default in GAL.');
        $this->mainBa->update(['status' => 'inactive']);
        $this->sa()->getJson('/api/v1/settings')
            ->assertJsonPath('expense_approval_default_warning', 'Only the Super Admin can approve expenses above the company default in GAL, MAIN.');
        $this->mainBa->update(['status' => 'active']);
        $this->userIn($this->gal, 'Branch Admin');
        $this->sa()->getJson('/api/v1/settings')->assertJsonPath('expense_approval_default_warning', null);
        // SHOULD 7: a branch on its own limit without an approver is listed too, marked.
        $this->kdyBa->update(['status' => 'inactive']);
        $this->kdyBa2->update(['status' => 'inactive']);
        $this->sa()->getJson('/api/v1/settings')
            ->assertJsonPath('expense_approval_default_warning', 'Only the Super Admin can approve expenses above the limit in KDY (own limit).');
        $this->kdyBa->update(['status' => 'active']);
        $this->setDefault('')->assertOk()->assertJsonPath('expense_approval_default_warning', null);
    }

    public function test_ac17_invalid_stored_default_reads_as_never_and_warns(): void
    {
        Setting::put('expense_approval_default_threshold', 'abc');
        Log::spy();
        $this->gal('1000000.00')->assertCreated()->assertJsonPath('status', 'posted');
        Log::shouldHaveReceived('warning')->withArgs(fn ($m) => str_contains($m, 'expense_approval_default_threshold'))->once();
        app(Settings::class)->flush();
        $this->sa()->getJson('/api/v1/settings')->assertOk()->assertJsonPath('expense_approval_default_threshold', null)
            ->assertJsonPath('expense_approval_default_warning', 'The stored expense approval default is not valid, so it holds no expense. Enter it again and save.');
    }

    public function test_ac18_branch_warning_on_the_effective_limit(): void
    {
        $this->ba->update(['status' => 'inactive']);
        $this->setDefault('30000.00')->assertOk();
        $this->mode($this->gal, 'default')->assertOk()
            ->assertJsonPath('expense_approval_warning', "Only the Super Admin can approve GAL's expenses above the limit.");
        $this->setDefault('')->assertOk();
        $this->mode($this->gal, 'default')->assertOk()->assertJsonPath('expense_approval_warning', null);
    }

    public function test_ac19_default_branches_are_the_active_ones_on_default(): void
    {
        $old = $this->makeBranch('OLD');
        $this->sa()->putJson("/api/v1/branches/{$old->id}", ['status' => 'inactive'])->assertOk();
        $this->assertSame(['GAL', 'MAIN'], array_column($this->sa()->getJson('/api/v1/settings')->json('expense_approval_default_branches'), 'code'));
        $this->sa()->getJson('/api/v1/settings')->assertJsonPath('expense_approval_default_branches.0', ['id' => $this->gal->id, 'code' => 'GAL', 'name' => $this->gal->name]);
    }

    public function test_ac20_a_new_branch_starts_on_the_company_default(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->makeBranch('BTC');
        $b = $this->branchRow('BTC');
        $this->assertSame(['default', null, '30000.00', 'company_default'],
            [$b['expense_approval_mode'], $b['expense_approval_own_threshold'], $b['expense_approval_threshold'], $b['expense_approval_source']]);
    }

    public function test_ac21_branch_users_read_the_effective_limit(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->mode($this->kdy, 'default')->assertOk();
        $rows = $this->as($this->csh, $this->kdy)->getJson('/api/v1/branches')->assertOk()->json();
        $this->assertSame(['KDY'], array_column($rows, 'code'));
        $this->assertSame('30000.00', $rows[0]['expense_approval_threshold']);
        $this->as($this->csh, $this->kdy)->getJson('/api/v1/expense-templates')->assertOk()->assertJsonPath('threshold', '30000.00');
        $this->as($this->csh, $this->kdy)->getJson('/api/v1/expense-approvals')->assertOk()->assertJsonPath('threshold', '30000.00');
        $this->as($this->csh, $this->kdy)->getJson('/api/v1/settings/public')->assertOk()->assertJsonPath('expense_approval_default_threshold', '30000.00');
        $this->sa()->getJson('/api/v1/expense-templates')->assertOk()->assertJsonPath('threshold', null);
        $this->sa()->getJson('/api/v1/expense-approvals')->assertOk()->assertJsonPath('threshold', null);
        $this->as($this->csh, $this->kdy)->getJson('/api/v1/settings')->assertForbidden();
    }

    public function test_ac24_ag064_holds_on_a_branch_on_the_default_with_the_same_amount(): void
    {
        $this->setDefault('50000.00')->assertOk();
        $this->mode($this->kdy, 'default')->assertOk();
        $e1 = $this->e1();
        $this->assertSame('50000.00', (string) $e1->approval_threshold);
        $this->assertSame('200000.00', $this->bal($this->kdyCash));
        $this->record('50000.00', '2026-11-19')->assertCreated()->assertJsonPath('status', 'posted');
        $this->approve($e1->id)->assertOk()->assertJsonPath('status', 'posted');
        $this->assertSame('75000.00', $this->bal($this->kdyCash));
        $this->assertVerifies();
    }

    public function test_ac25_branches_not_on_the_default_are_listed(): void
    {
        $this->mode($this->kdy, 'own', '100000.00')->assertOk();
        $this->mode($this->gal, 'none')->assertOk();
        $s = $this->sa()->getJson('/api/v1/settings')->assertOk();
        $this->assertSame(['MAIN'], array_column($s->json('expense_approval_default_branches'), 'code'));
        $this->assertSame([
            ['id' => $this->gal->id, 'code' => 'GAL', 'name' => $this->gal->name, 'mode' => 'none', 'own_threshold' => null],
            ['id' => $this->kdy->id, 'code' => 'KDY', 'name' => $this->kdy->name, 'mode' => 'own', 'own_threshold' => '100000.00'],
        ], $s->json('expense_approval_other_branches'));
    }

    public function test_ac26_the_default_change_records_every_branch_on_it(): void
    {
        $old = $this->makeBranch('OLD');
        $this->sa()->putJson("/api/v1/branches/{$old->id}", ['status' => 'inactive'])->assertOk();
        $this->setDefault('30000.00')->assertOk();
        $row = $this->lastAudit('settings.updated');
        $this->assertSame('30000.00', $row->new_values['expense_approval_default_threshold']);
        $this->assertSame(array_map(fn ($b) => self::sorted($b), [
            ['id' => $this->gal->id, 'code' => 'GAL', 'status' => 'active'],
            ['id' => $this->main->id, 'code' => 'MAIN', 'status' => 'active'],
            ['id' => $old->id, 'code' => 'OLD', 'status' => 'inactive'],
        ]), array_map(fn ($b) => self::sorted($b), $row->new_values['expense_approval_default_branches']));
        $this->assertArrayNotHasKey('expense_approval_default_branches', $row->old_values);

        $this->sa()->putJson('/api/v1/settings', ['company_name' => 'Gold Traders'])->assertOk();
        $this->assertArrayNotHasKey('expense_approval_default_branches', $this->lastAudit('settings.updated')->new_values);
    }

    public function test_ac27_evidence_of_the_limit_an_expense_passed(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $id = $this->gal('29000.00')->assertCreated()->assertJsonPath('status', 'posted')->json('id');
        $a = $this->txnAudit($id, 'transaction.expense');
        $this->assertSame(['30000.00', 'company_default'], [$a->new_values['approval_limit'], $a->new_values['approval_limit_source']]);
        $this->assertArrayNotHasKey('approval', $a->new_values);

        $kdy = $this->record('1000.00', '2026-11-20')->assertCreated()->assertJsonPath('status', 'posted')->json('id');
        $this->assertSame(['50000.00', 'branch'], [$this->txnAudit($kdy, 'transaction.expense')->new_values['approval_limit'],
            $this->txnAudit($kdy, 'transaction.expense')->new_values['approval_limit_source']]);

        $this->mode($this->gal, 'none')->assertOk();
        $id = $this->gal('29000.00')->assertCreated()->assertJsonPath('status', 'posted')->json('id');
        $values = $this->txnAudit($id, 'transaction.expense')->new_values;
        $this->assertArrayNotHasKey('approval_limit', $values);
        $this->assertArrayNotHasKey('approval_limit_source', $values);
    }

    public function test_ac28_loosening_alerts_the_other_super_admins(): void
    {
        $s2 = User::factory()->create(['status' => 'active', 'is_super_admin' => true]);
        $s1 = $this->admin;

        // Tightening sends nothing: a first default, a lower own limit.
        $this->setDefault('10000.00')->assertOk();
        $this->mode($this->kdy, 'own', '40000.00')->assertOk();
        $this->assertSame([0, 0], [$this->alerts($s2), $this->alerts($s1)]);

        // Raising the default.
        $this->setDefault('30000.00')->assertOk();
        $this->assertSame([1, 0], [$this->alerts($s2), $this->alerts($s1)]);
        $n = DB::table('notifications')->where('type', InAppNotification::EXPENSE_APPROVAL_LOOSENED)->where('notifiable_id', $s2->id)->orderByDesc('created_at')->first();
        $data = json_decode($n->data, true);
        $this->assertSame('Expense approval loosened in GAL, MAIN', $data['title']);
        $this->assertStringContainsString('GAL: 10,000.00 -> 30,000.00; MAIN: 10,000.00 -> 30,000.00.', $data['body']);

        // A branch set to "No approval needed".
        $this->mode($this->gal, 'none')->assertOk();
        $this->assertSame(2, $this->alerts($s2));
        $this->assertStringContainsString('GAL: 30,000.00 -> never.', json_decode(DB::table('notifications')
            ->where('type', InAppNotification::EXPENSE_APPROVAL_LOOSENED)->where('notifiable_id', $s2->id)->get()->last()->data, true)['body']);

        // A branch's effective limit raised (own 40,000.00 -> 100,000.00).
        $this->mode($this->kdy, 'own', '100000.00')->assertOk();
        $this->assertSame(3, $this->alerts($s2));

        // Clearing the default (MAIN uses it).
        $this->setDefault('')->assertOk();
        $this->assertSame([4, 0], [$this->alerts($s2), $this->alerts($s1)]);

        // Tightening again sends nothing.
        $this->mode($this->kdy, 'own', '1000.00')->assertOk();
        $this->mode($this->gal, 'default')->assertOk();
        $this->assertSame(4, $this->alerts($s2));
        $this->assertSame(0, DB::table('notifications')->where('type', InAppNotification::EXPENSE_APPROVAL_LOOSENED)
            ->whereNotIn('notifiable_id', [$s2->id])->count());
    }

    /** Reviewer SHOULD-FIX 1: the branch audit uses the company default in the database, not the request's cached copy. */
    public function test_branch_audit_reads_the_company_default_fresh(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->assertSame(3000000, app(Settings::class)->expenseApprovalDefaultThresholdCents()); // memo loaded
        // A parallel default change the memo does not see (no Setting::saved flush).
        DB::table('settings')->where('key', 'expense_approval_default_threshold')->update(['value' => '4000000']);

        $this->mode($this->gal, 'none')->assertOk();
        $this->assertSame('40000.00', $this->lastAudit('branch.updated')->old_values['expense_approval_threshold']);

        DB::table('settings')->where('key', 'expense_approval_default_threshold')->update(['value' => '2000000']);
        $this->mode($this->kdy, 'default')->assertOk()->assertJsonPath('expense_approval_threshold', '20000.00');
        $this->assertSame('20000.00', $this->lastAudit('branch.updated')->new_values['expense_approval_threshold']);
    }

    /** Reviewer SHOULD-FIX 2: the hold decision reads the company default fresh, with the same parsing. */
    public function test_hold_reads_the_company_default_fresh(): void
    {
        $this->setDefault('30000.00')->assertOk();
        $this->assertSame(3000000, app(Settings::class)->expenseApprovalDefaultThresholdCents()); // memo loaded
        DB::table('settings')->where('key', 'expense_approval_default_threshold')->update(['value' => '1000000']);
        $this->gal('20000.00')->assertCreated()->assertJsonPath('status', 'pending')->assertJsonPath('approval_threshold', '10000.00');

        // Not integer cents = never, as for the cached reader.
        DB::table('settings')->where('key', 'expense_approval_default_threshold')->update(['value' => 'abc']);
        $this->gal('900000.00')->assertCreated()->assertJsonPath('status', 'posted');
    }
}
