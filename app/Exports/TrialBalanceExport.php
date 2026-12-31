<?php

namespace App\Exports;

use Modules\Accounting\Utils\TrialBalanceCalculator;
use Maatwebsite\Excel\Concerns\FromArray;
use Maatwebsite\Excel\Concerns\WithHeadings;

class TrialBalanceExport implements FromArray, WithHeadings
{
    protected $rows;
    protected $summary;

    public function __construct(array $rows, array $summary)
    {
        $this->rows = $rows;
        $this->summary = $summary;
    }

    public function headings(): array
    {
        return ['Account Code', 'Account Name', 'Opening Balance (debit positive / credit negative)', 'Debit', 'Credit', 'Closing Balance (debit positive / credit negative)'];
    }

    public function array(): array
    {
        $rows = $this->rows;
        $rows[] = [];
        $rows[] = ['Business-wide grand totals', '', TrialBalanceCalculator::subtract($this->summary['opening_debit'], $this->summary['opening_credit']), $this->summary['period_debit'], $this->summary['period_credit'], TrialBalanceCalculator::subtract($this->summary['closing_debit'], $this->summary['closing_credit'])];
        return $rows;
    }
}
