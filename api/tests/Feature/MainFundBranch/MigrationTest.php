<?php

namespace Tests\Feature\MainFundBranch;

use App\Models\AuditLog;
use App\Models\Role;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\PermissionSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * docs/specs/main-admin-fund-branch.md ACs 14-16 (R9): fresh seed, the upgrade migration (templates and unchanged MAIN
 * Branch Admin copies only, audited, resumable, clean rollback) and an upgrade from before AG-051 in one deploy.
 * No RefreshDatabase: the test changes the schema and MySQL commits DDL. It starts from migrate:fresh and, on MySQL,
 * leaves an empty migrated database for the tests that follow.
 */
class MigrationTest extends TestCase
{
    private const FILE = 'database/migrations/2026_12_29_000000_main_fund_branch.php';

    private const KEY = 'transfer.fund_branch';

    protected function setUp(): void
    {
        parent::setUp();
        $this->artisan('migrate:fresh', ['--force' => true])->assertExitCode(0);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        if (DB::connection()->getDriverName() === 'mysql') {
            $this->artisan('migrate:fresh', ['--force' => true]);
        }
        parent::tearDown();
    }

    private function rollback(string $file = self::FILE): void
    {
        $this->artisan('migrate:rollback', ['--path' => $file, '--force' => true])->assertExitCode(0);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    private function templates(): array
    {
        return Role::whereNull('branch_id')->orderBy('id')->get()->mapWithKeys(fn (Role $r) => [$r->name => $r->permissionKeys()])->all();
    }

    private function copy(int $branchId, string $name, array $keys): int
    {
        $now = now();
        $id = DB::table('roles')->insertGetId(['name' => $name, 'guard_name' => 'web', 'branch_id' => $branchId, 'created_at' => $now, 'updated_at' => $now]);
        foreach (DB::table('permissions')->whereIn('name', $keys)->pluck('id') as $pid) {
            DB::table('role_has_permissions')->insert(['permission_id' => $pid, 'role_id' => $id]);
        }

        return $id;
    }

    private function kdy(): int
    {
        $now = now();

        return DB::table('branches')->insertGetId(['code' => 'KDY', 'name' => 'Kandy', 'is_main' => false, 'status' => 'active', 'created_at' => $now, 'updated_at' => $now]);
    }

    /** AC 14: a fresh install has the key on the Branch Admin template only. */
    public function test_ac14_fresh_seed_gives_the_key_to_branch_admin_only(): void
    {
        $this->assertContains(self::KEY, PermissionSeeder::PERMISSIONS);
        $this->assertSame(1, DB::table('permissions')->where('name', self::KEY)->count());
        $t = $this->templates();
        $this->assertContains(self::KEY, $t['Branch Admin']);
        foreach (['Accountant', 'Cashier', 'Viewer'] as $name) {
            $this->assertNotContains(self::KEY, $t[$name], $name);
        }
    }

    /** AC 15: the migration on an existing install, run twice, then rolled back. */
    public function test_ac15_existing_install_upgrade_and_rollback(): void
    {
        $this->rollback();
        $this->assertFalse(DB::table('permissions')->where('name', self::KEY)->exists());
        $this->assertNotContains(self::KEY, $this->templates()['Branch Admin']);

        $main = (int) DB::table('branches')->where('is_main', true)->value('id');
        $kdy = $this->kdy();
        $all = DB::table('permissions')->pluck('name')->all();
        $mainFull = $this->copy($main, 'Branch Admin', $all);
        $mainNarrow = $this->copy($main, 'Main Clerk', array_diff($all, ['audit.view']));
        $kdyFull = $this->copy($kdy, 'Branch Admin', array_diff($all, ['transfer.approve']));
        $before = fn (int $id) => DB::table('role_has_permissions')->where('role_id', $id)->pluck('permission_id')->sort()->values()->all();
        [$narrowBefore, $kdyBefore] = [$before($mainNarrow), $before($kdyFull)];

        Log::spy();
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        app(PermissionRegistrar::class)->forgetCachedPermissions();
        Log::shouldHaveReceived('info')->with('main_fund_branch: transfer.fund_branch granted to 1 MAIN role(s).')->once();

        $t = $this->templates();
        $this->assertContains(self::KEY, $t['Branch Admin']);
        foreach (['Accountant', 'Cashier', 'Viewer'] as $name) {
            $this->assertNotContains(self::KEY, $t[$name], $name);
        }
        $this->assertContains(self::KEY, Role::find($mainFull)->permissionKeys());
        $this->assertSame($narrowBefore, $before($mainNarrow));
        $this->assertSame($kdyBefore, $before($kdyFull));
        $audit = AuditLog::where('event', 'role.updated')->where('new_values->source', 'migration main_fund_branch')->sole();
        $this->assertSame([$mainFull, $main], [(int) $audit->auditable_id, (int) $audit->branch_id]);
        $this->assertSame([self::KEY], array_values(array_diff($audit->new_values['permissions'], $audit->old_values['permissions'])));
        // Review: the template grant is audited too, under its own source (so the release note's source lists MAIN roles only).
        $tpl = AuditLog::where('event', 'role.updated')->where('new_values->source', 'migration main_fund_branch template')->sole();
        $this->assertSame([Role::whereNull('branch_id')->where('name', 'Branch Admin')->value('id'), null], [(int) $tpl->auditable_id, $tpl->branch_id]);
        $this->assertSame([self::KEY], array_values(array_diff($tpl->new_values['permissions'], $tpl->old_values['permissions'])));

        // Running again (a partial run, or the seeder afterwards) changes nothing.
        (require base_path(self::FILE))->up();
        $this->seed(PermissionSeeder::class);
        $this->assertSame($t, $this->templates());
        $this->assertSame(1, DB::table('permissions')->where('name', self::KEY)->count());
        $this->assertSame(1, AuditLog::where('new_values->source', 'migration main_fund_branch')->count());
        $this->assertSame(1, AuditLog::where('new_values->source', 'migration main_fund_branch template')->count());

        // Rollback: the key and its grants go, one audited role.updated row per role that loses it.
        $holders = DB::table('role_has_permissions')->whereIn('permission_id', DB::table('permissions')->where('name', self::KEY)->pluck('id'))->count();
        $this->assertSame(2, $holders);
        $audited = AuditLog::where('event', 'role.updated')->where('new_values->source', 'rollback main_fund_branch')->count();
        $this->rollback();
        $this->assertFalse(DB::table('permissions')->where('name', self::KEY)->exists());
        $this->assertNotContains(self::KEY, Role::find($mainFull)->permissionKeys());
        $this->assertNotContains(self::KEY, $this->templates()['Branch Admin']);
        $this->assertSame($audited + $holders, AuditLog::where('event', 'role.updated')->where('new_values->source', 'rollback main_fund_branch')->count());
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
    }

    /** AC 16: an upgrade from before AG-051 in one deploy: the earlier migrations still find the full copies. */
    public function test_ac16_pre_ag051_install_upgraded_in_one_deploy(): void
    {
        $this->rollback();
        // Later tables reference bank_statements (MySQL refuses to drop a referenced table): roll them back first.
        $this->rollback('database/migrations/2026_12_07_000000_reconciliation_checks.php');
        $this->rollback('database/migrations/2026_12_06_000000_bank_statement_attachments.php');
        $this->rollback('database/migrations/2026_12_01_000000_bank_reconciliation.php');
        $this->rollback('database/migrations/2026_11_30_000000_expense_approvals.php');
        $this->rollback('database/migrations/2026_11_29_000000_create_notifications_table.php');
        $this->rollback('database/migrations/2026_11_28_000000_transfer_approvals.php');
        $later = ['transfer.approve', 'expense.approve', 'account.reconcile', 'account.reconcile_check', self::KEY];
        $this->assertFalse(DB::table('permissions')->whereIn('name', $later)->exists());

        $main = (int) DB::table('branches')->where('is_main', true)->value('id');
        $kdy = $this->kdy();
        $old = DB::table('permissions')->pluck('name')->all();
        $mainAdmin = $this->copy($main, 'Branch Admin', $old);
        $kdyAdmin = $this->copy($kdy, 'Branch Admin', $old);

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $mainKeys = Role::find($mainAdmin)->permissionKeys();
        foreach ($later as $key) {
            $this->assertContains($key, $mainKeys, "MAIN {$key}");
        }
        $kdyKeys = Role::find($kdyAdmin)->permissionKeys();
        foreach (['expense.approve', 'account.reconcile', 'account.reconcile_check'] as $key) {
            $this->assertContains($key, $kdyKeys, "KDY {$key}");
        }
        $this->assertNotContains('transfer.approve', $kdyKeys);
        $this->assertNotContains(self::KEY, $kdyKeys);
    }
}
