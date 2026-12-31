<?php

namespace Modules\Accounting\Utils;

/** Keep ledger amounts as four-place decimal strings throughout calculations. */
class TrialBalanceCalculator
{
    public static function balances($openingNet, $periodDebit, $periodCredit)
    {
        $openingNet = self::add((string) $openingNet, '0');
        $periodDebit = self::add((string) $periodDebit, '0');
        $periodCredit = self::add((string) $periodCredit, '0');
        $closingNet = self::subtract(self::add($openingNet, $periodDebit), $periodCredit);

        return [
            'opening_debit' => self::compare($openingNet, '0') > 0 ? $openingNet : '0.0000',
            'opening_credit' => self::compare($openingNet, '0') < 0 ? self::subtract('0', $openingNet) : '0.0000',
            'period_debit' => $periodDebit,
            'period_credit' => $periodCredit,
            'closing_debit' => self::compare($closingNet, '0') > 0 ? $closingNet : '0.0000',
            'closing_credit' => self::compare($closingNet, '0') < 0 ? self::subtract('0', $closingNet) : '0.0000',
        ];
    }

    /** Add descendant balances to a node exactly once, retaining its direct postings. */
    public static function rollup($node)
    {
        foreach ($node->children_nodes as $child) {
            self::rollup($child);
            foreach (['opening_debit', 'opening_credit', 'period_debit', 'period_credit', 'closing_debit', 'closing_credit'] as $field) {
                $node->{$field} = self::add((string) $node->{$field}, (string) $child->{$field});
            }
        }

        return $node;
    }

    public static function add($left, $right)
    {
        return function_exists('bcadd') ? bcadd((string) $left, (string) $right, 4) : number_format((float) $left + (float) $right, 4, '.', '');
    }

    public static function subtract($left, $right)
    {
        return function_exists('bcsub') ? bcsub((string) $left, (string) $right, 4) : number_format((float) $left - (float) $right, 4, '.', '');
    }

    public static function compare($left, $right)
    {
        return function_exists('bccomp') ? bccomp((string) $left, (string) $right, 4) : (((float) $left <=> (float) $right));
    }
}
