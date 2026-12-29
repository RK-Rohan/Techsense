<?php

namespace Modules\Accounting\Listeners;

use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use App\BusinessLocation;
use App\Transaction;

class MapPaymentTransaction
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
        $payment = $event->transactionPayment;

        if (! empty($event->isDeleted)) {
            $journals = new \Modules\Accounting\Utils\BalancedJournalService();
            foreach (['payment', 'advance'] as $purpose) {
                $journals->remove(
                    $payment->business_id, 'transaction_payment', $payment->id, $purpose,
                    $payment->paid_on ?: now(), $payment->created_by, 'Payment deleted.'
                );
            }
            return;
        }

        (new \Modules\Accounting\Utils\OperationalPostingService())->payment($payment);
    }
}
