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
        $transaction = $event->transaction;
        $problems = new \Modules\Accounting\Utils\JournalProblemService();
        $problems->run(
            $transaction->business_id,
            'transaction',
            $transaction->id,
            $transaction->type === 'sell_return' ? 'sales_return' : 'sales_invoice',
            $transaction->invoice_no ?: $transaction->ref_no,
            function () use ($posting, $transaction, $event) {
                if ($transaction->type === 'sell_return') {
                    return $posting->sellReturn($transaction, ! empty($event->isDeleted));
                }
                if (! empty($event->isDeleted)) {
                    $journals = new \Modules\Accounting\Utils\BalancedJournalService();
                    $journals->remove(
                        $transaction->business_id, 'transaction', $transaction->id, 'sales_invoice',
                        $transaction->transaction_date ?: now(), $transaction->created_by, 'Sales deleted.'
                    );
                    return $journals->remove(
                        $transaction->business_id, 'transaction', $transaction->id, 'delivery_cogs',
                        $transaction->transaction_date ?: now(), $transaction->created_by, 'Sales deleted.'
                    );
                }
                return $posting->sell($transaction);
            }
        );
    }
}
