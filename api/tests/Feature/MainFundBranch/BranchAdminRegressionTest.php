<?php

namespace Tests\Feature\MainFundBranch;

use App\Support\Money;

/**
 * docs/specs/main-admin-fund-branch.md section 6a, ACs 23-25 and 28 (accounting review MUST 2 and MUST 3): a non-main
 * Branch Admin sends from their own branch only, to any branch or to Main; a top-up eliminates in the consolidation.
 */
class BranchAdminRegressionTest extends MainFundBranchTestCase
{
    private const NOV = ['from' => '2026-11-01', 'to' => '2026-11-30'];

    private function report(string $name, array $q = []): array
    {
        return $this->sa()->getJson("/api/v1/reports/{$name}?".http_build_query($q + self::NOV))->assertOk()->json();
    }

    /** AC 23: KDY -> GAL is a branch transfer through head office, balanced per branch; no income or expense. */
    public function test_ac23_kdy_branch_admin_sends_to_another_branch(): void
    {
        $ie = $this->report('income-expense');
        $t = $this->kdyTransfer($this->galCash, '10000.00')->assertCreated()->json();

        $this->assertSame(['branch_transfer', 'posted', $this->kdy->id, $this->gal->id], [$t['type'], $t['status'], $t['branch_id'], $t['related_branch_id']]);
        $this->assertMatchesRegularExpression('/^KDY-TRF-\d{4}-\d{6}$/', $t['ref_no']);
        $this->assertBalancedPerBranch($t['id']);
        $this->assertEqualsCanonicalizing([$this->kdy->id, $this->main->id, $this->gal->id], $this->lines($t['id'])->pluck('branch_id')->unique()->values()->all());
        $this->assertSame('90000.00', $this->bal($this->kdyCash));
        $this->assertSame('60000.00', $this->bal($this->galCash));
        $this->assertEquals($ie, $this->report('income-expense'));
    }

    /** AC 24: KDY -> MAIN is a fund return. */
    public function test_ac24_kdy_branch_admin_returns_funds_to_main(): void
    {
        $t = $this->kdyTransfer($this->mainAcc, '5000.00')->assertCreated()->json();
        $this->assertSame(['fund_return', 'posted'], [$t['type'], $t['status']]);
        $this->assertSame('855000.00', $this->bal($this->mainAcc));
    }

    /** AC 25: own branch only (404 from GAL's or MAIN's account, 403 in a branch they are not a member of); lists. */
    public function test_ac25_own_branch_only(): void
    {
        $before = $this->state();
        $this->kdyTransfer($this->kdyCash, '1000.00', from: $this->galCash)->assertNotFound();
        $this->kdyTransfer($this->kdyCash, '1000.00', from: $this->mainAcc)->assertNotFound();
        $this->kdyTransfer($this->kdyCash, '1000.00', from: $this->galCash, branch: $this->gal)->assertForbidden();
        $this->assertSame($before, $this->state());

        $mine = $this->as($this->kdyBa, $this->kdy)->getJson('/api/v1/accounts')->assertOk()->json();
        $this->assertNotEmpty($mine);
        $this->assertSame([$this->kdy->id], collect($mine)->pluck('branch_id')->unique()->values()->all());
        $dest = $this->as($this->kdyBa, $this->kdy)->getJson('/api/v1/accounts/destinations')->assertOk()->json();
        $ids = collect($dest)->pluck('id')->all();
        foreach ([$this->mainAcc, $this->kdyCash, $this->galCash] as $a) {
            $this->assertContains($a->id, $ids);
        }
    }

    /** AC 28: a top-up by MAIN-BA is no income or expense; branches add up to the consolidation; BCA / HO eliminate. */
    public function test_ac28_top_up_eliminates_in_the_consolidation(): void
    {
        $ie = $this->report('income-expense');
        $cf = $this->report('cash-flow');
        $this->topUp()->assertCreated();

        $this->assertEquals($ie, $this->report('income-expense'));
        $after = $this->report('cash-flow');
        foreach (['income', 'expenses', 'opening', 'closing', 'funds_received', 'transfers_in', 'transfers_out'] as $k) {
            $this->assertSame($cf['total'][$k], $after['total'][$k], "consolidated cash flow {$k}");
        }

        $bc = $this->report('branch-comparison');
        foreach (['opening', 'income', 'expenses', 'closing'] as $col) {
            $this->assertSame(Money::toCents($bc['total'][$col]), collect($bc['rows'])->sum(fn ($x) => Money::toCents($x[$col])), "sum of branches = consolidated ({$col})");
        }

        $tb = $this->report('trial-balance', ['view' => 'consolidated']);
        $this->assertTrue($tb['balanced']);
        $ho = Money::toCents($this->ho($this->kdy)->ledgerBalance());
        $bca = Money::toCents($this->bca($this->kdy)->ledgerBalance());
        $this->assertNotSame(0, $ho);
        $this->assertSame(0, $ho + $bca);
        $this->assertSame('0.00', $tb['totals']['elimination']);
        $this->artisan('ledger:verify')->assertExitCode(0);
    }
}
