<?php

namespace Tests\Feature\ExpenseApprovals;

use App\Models\AuditLog;
use App\Models\Branch;
use App\Services\ExpenseApprovals;
use App\Support\Settings;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * docs/specs/expense-approval-default-limit.md AC 1 and AC 22: the migration on an install with limits, resumable, and
 * its rollback. No RefreshDatabase: the test changes the schema and MySQL commits DDL. It starts from migrate:fresh and,
 * on MySQL, leaves an empty migrated database for the tests that follow.
 */
class DefaultLimitMigrationTest extends TestCase
{
    private const FILE = 'database/migrations/2026_12_22_000000_expense_approval_default_limit.php';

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

    private function rollback(): void
    {
        $this->artisan('migrate:rollback', ['--path' => self::FILE, '--force' => true])->assertExitCode(0);
    }

    private function branch(string $code, ?int $cents, string $status = 'active'): int
    {
        $now = now();

        return DB::table('branches')->insertGetId(['code' => $code, 'name' => "Branch {$code}", 'is_main' => false, 'status' => $status,
            'expense_approval_threshold_cents' => $cents, 'created_at' => $now, 'updated_at' => $now]);
    }

    private function modes(): array
    {
        return DB::table('branches')->orderBy('code')->get(['code', 'expense_approval_mode', 'expense_approval_threshold_cents'])
            ->mapWithKeys(fn ($r) => [$r->code => [$r->expense_approval_mode, $r->expense_approval_threshold_cents === null ? null : (int) $r->expense_approval_threshold_cents]])->all();
    }

    public function test_ac1_and_ac22_existing_limits_become_own_and_nothing_changes(): void
    {
        $this->rollback();
        $this->assertFalse(Schema::hasColumn('branches', 'expense_approval_mode'));
        $this->branch('KDY', 5000000);
        $this->branch('GAL', null);
        $this->branch('OLD', 1200000, 'inactive');
        DB::table('settings')->where('key', 'expense_approval_default_threshold')->delete();
        $audits = AuditLog::count();

        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $expected = ['GAL' => ['default', null], 'KDY' => ['own', 5000000], 'MAIN' => ['default', null], 'OLD' => ['own', 1200000]];
        $this->assertSame($expected, $this->modes());
        $this->assertTrue(DB::table('settings')->where('key', 'expense_approval_default_threshold')->exists());
        $this->assertNull(DB::table('settings')->where('key', 'expense_approval_default_threshold')->value('value'));
        $this->assertSame($audits, AuditLog::count());
        app(Settings::class)->flush();
        $approvals = app(ExpenseApprovals::class);
        $this->assertSame(['cents' => 5000000, 'source' => 'branch'], $approvals->effectiveLimit(Branch::where('code', 'KDY')->first()));
        $this->assertSame(['cents' => null, 'source' => 'company_default'], $approvals->effectiveLimit(Branch::where('code', 'GAL')->first()));

        // Running up again gives the same result.
        (require base_path(self::FILE))->up();
        $this->assertSame($expected, $this->modes());
        $this->assertSame(1, DB::table('settings')->where('key', 'expense_approval_default_threshold')->count());

        // AC 22: rollback with no company default keeps the own amounts.
        $this->rollback();
        $this->assertFalse(Schema::hasColumn('branches', 'expense_approval_mode'));
        $this->assertSame(5000000, (int) DB::table('branches')->where('code', 'KDY')->value('expense_approval_threshold_cents'));
        $this->assertNull(DB::table('branches')->where('code', 'GAL')->value('expense_approval_threshold_cents'));
        $this->artisan('migrate', ['--force' => true])->assertExitCode(0);
        $this->assertSame($expected, $this->modes());
    }

    public function test_ac22_rollback_refuses_while_a_company_default_is_set(): void
    {
        $this->branch('KDY', 5000000);
        DB::table('branches')->where('code', 'KDY')->update(['expense_approval_mode' => 'own']);
        DB::table('settings')->where('key', 'expense_approval_default_threshold')->update(['value' => '3000000']);
        $before = $this->modes();
        try {
            (require base_path(self::FILE))->down();
            $this->fail('Rollback did not refuse.');
        } catch (RuntimeException $e) {
            $this->assertSame('Rollback stopped before any change: a company default expense approval limit is set and branches using it '
                .'would stop holding expenses. Clear it on the Settings screen first (audited), then roll back.', $e->getMessage());
        }
        $this->assertTrue(Schema::hasColumn('branches', 'expense_approval_mode'));
        $this->assertSame($before, $this->modes());
        $this->assertSame('3000000', DB::table('settings')->where('key', 'expense_approval_default_threshold')->value('value'));
    }
}
