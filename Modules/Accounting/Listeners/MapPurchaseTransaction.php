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
        $transaction = $event->transaction;
        $problems = new \Modules\Accounting\Utils\JournalProblemService();
        $problems->run(
            $transaction->business_id,
            'transaction',
            $transaction->id,
            $transaction->type === 'purchase_return' ? 'purchase_return' : 'purchase_receipt',
            $transaction->ref_no ?: $transaction->invoice_no,
            function () use ($posting, $transaction, $event) {
                if ($transaction->type === 'purchase_return') {
                    return $posting->purchaseReturn($transaction, ! empty($event->isDeleted));
                }
                if (! empty($event->isDeleted)) {
                    return (new \Modules\Accounting\Utils\BalancedJournalService())->remove(
                        $transaction->business_id, 'transaction', $transaction->id, 'purchase_receipt',
                        $transaction->transaction_date ?: now(), $transaction->created_by, 'Purchase deleted.'
                    );
                }
                return $posting->purchase($transaction);
            }
        );
    }
}
