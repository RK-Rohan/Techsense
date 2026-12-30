<?php

namespace Modules\Accounting\Listeners;

use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\BusinessLocation;

class MapExpenseTransactions
{
    /**
     * Create the event listener.
     *
     * @return void
     */
    public function __construct()
    {
        //
    }

    /**
     * Handle the event.
     *
     * @param  object  $event
     * @return void
     */
    public function handle($event)
    {
        $posting = new \Modules\Accounting\Utils\OperationalPostingService();
        $expense = $event->expense;
        (new \Modules\Accounting\Utils\JournalProblemService())->run(
            $expense->business_id, 'transaction', $expense->id, 'expense', $expense->ref_no,
            function () use ($posting, $expense, $event) {
                if (! empty($event->isDeleted)) {
                    return (new \Modules\Accounting\Utils\BalancedJournalService())->remove(
                        $expense->business_id, 'transaction', $expense->id, 'expense',
                        $expense->transaction_date ?: now(), $expense->created_by, 'Expense deleted.'
                    );
                }
                return $posting->expense($expense);
            }
        );
    }
}
