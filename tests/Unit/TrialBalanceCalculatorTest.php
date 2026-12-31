<?php

namespace Tests\Unit;

use Modules\Accounting\Utils\TrialBalanceCalculator;
use App\Exports\TrialBalanceExport;
use PHPUnit\Framework\TestCase;

class TrialBalanceCalculatorTest extends TestCase
{
    public function test_opening_and_closing_balances_preserve_debit_and_credit_signs()
    {
        $this->assertEquals([
            'opening_debit' => 100.0, 'opening_credit' => 0.0,
            'period_debit' => 25.0, 'period_credit' => 40.0,
            'closing_debit' => 85.0, 'closing_credit' => 0.0,
        ], TrialBalanceCalculator::balances(100, 25, 40));

        $credit = TrialBalanceCalculator::balances(-100, 10, 30);
        $this->assertEquals(100, $credit['opening_credit']);
        $this->assertEquals(120, $credit['closing_credit']);
        $this->assertEquals(0, $credit['closing_debit']);
    }

    public function test_parent_rollup_counts_direct_postings_and_children_once()
    {
        $leaf = (object) ['children_nodes' => [], 'opening_debit' => 0, 'opening_credit' => 0, 'period_debit' => 30, 'period_credit' => 5, 'closing_debit' => 25, 'closing_credit' => 0];
        $parent = (object) ['children_nodes' => [$leaf], 'opening_debit' => 10, 'opening_credit' => 0, 'period_debit' => 20, 'period_credit' => 0, 'closing_debit' => 30, 'closing_credit' => 0];

        TrialBalanceCalculator::rollup($parent);

        $this->assertEquals(50, $parent->period_debit);
        $this->assertEquals(5, $parent->period_credit);
        $this->assertEquals(55, $parent->closing_debit);
        $this->assertEquals(10, $parent->opening_debit);
    }

    public function test_excel_export_keeps_the_hierarchy_rows_and_business_totals()
    {
        $export = new TrialBalanceExport([
            ['', 'Assets', 0, 100, 0, 100],
            ['1010', '  Cash', 0, 100, 0, 100],
        ], [
            'opening_debit' => 0, 'opening_credit' => 0, 'period_debit' => 100,
            'period_credit' => 0, 'closing_debit' => 100, 'closing_credit' => 0,
        ]);

        $this->assertSame('Account Code', $export->headings()[0]);
        $rows = $export->array();
        $this->assertCount(4, $rows);
        $this->assertSame('  Cash', $rows[1][1]);
        $this->assertEquals(100, $rows[3][3]);
    }
}
