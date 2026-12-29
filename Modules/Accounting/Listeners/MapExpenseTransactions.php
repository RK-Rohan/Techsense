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
        if (! empty($event->isDeleted)) {
            (new \Modules\Accounting\Utils\BalancedJournalService())->remove(
                $event->expense->business_id, 'transaction', $event->expense->id, 'expense',
                $event->expense->transaction_date ?: now(), $event->expense->created_by, 'Expense deleted.'
            );
            return;
        }

        $posting->expense($event->expense);
    }
}
