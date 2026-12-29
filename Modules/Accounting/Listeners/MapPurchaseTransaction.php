<?php

namespace Modules\Accounting\Listeners;

use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\Events\PurchaseCreatedOrModified;
use App\BusinessLocation;

class MapPurchaseTransaction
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
    public function handle(PurchaseCreatedOrModified $event)
    {
        $posting = new \Modules\Accounting\Utils\OperationalPostingService();
        if ($event->transaction->type === 'purchase_return') {
            $posting->purchaseReturn($event->transaction, ! empty($event->isDeleted));
            return;
        }
        if (! empty($event->isDeleted)) {
            (new \Modules\Accounting\Utils\BalancedJournalService())->remove(
                $event->transaction->business_id, 'transaction', $event->transaction->id, 'purchase_receipt',
                $event->transaction->transaction_date ?: now(), $event->transaction->created_by, 'Purchase deleted.'
            );
            return;
        }

        $posting->purchase($event->transaction);
    }
}
