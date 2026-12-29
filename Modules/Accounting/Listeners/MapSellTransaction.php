<?php

namespace Modules\Accounting\Listeners;

use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\Events\SellCreatedOrModified;
use App\BusinessLocation;

class MapSellTransaction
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
    public function handle(SellCreatedOrModified $event)
    {
        $posting = new \Modules\Accounting\Utils\OperationalPostingService();
        if ($event->transaction->type === 'sell_return') {
            $posting->sellReturn($event->transaction, ! empty($event->isDeleted));
            return;
        }
        if (! empty($event->isDeleted)) {
            (new \Modules\Accounting\Utils\BalancedJournalService())->remove(
                $event->transaction->business_id, 'transaction', $event->transaction->id, 'sales_invoice',
                $event->transaction->transaction_date ?: now(), $event->transaction->created_by, 'Sales deleted.'
            );
            return;
        }
        $posting->sell($event->transaction);
    }
}
