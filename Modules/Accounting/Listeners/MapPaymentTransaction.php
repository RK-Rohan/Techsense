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
        $transaction = $payment->transaction;
        $sourceKind = $transaction ? $transaction->type.'_payment' : 'advance';
        if ($transaction && ! in_array($transaction->type, ['sell', 'purchase', 'sell_return', 'purchase_return', 'expense'], true)) {
            return;
        }
        $businessId = $payment->business_id ?: optional($transaction)->business_id;
        if (! $businessId) {
            return;
        }
        (new \Modules\Accounting\Utils\JournalProblemService())->run(
            $businessId,
            'transaction_payment',
            $payment->id,
            $sourceKind,
            $payment->payment_ref_no ?: 'Payment '.$payment->id,
            function () use ($event, $payment) {
                if (! empty($event->isDeleted)) {
                    $journals = new \Modules\Accounting\Utils\BalancedJournalService();
                    foreach (['payment', 'advance'] as $purpose) {
                        $journals->remove(
                            $payment->business_id, 'transaction_payment', $payment->id, $purpose,
                            $payment->paid_on ?: now(), $payment->created_by, 'Payment deleted.'
                        );
                    }
                    return true;
                }
                $result = (new \Modules\Accounting\Utils\OperationalPostingService())->payment($payment);
                if (! $result && ! $payment->transaction && (! $payment->is_advance || empty($payment->payment_for))) {
                    throw new \DomainException('Payment is not linked to a supported invoice or a valid advance contact.');
                }
                return $result;
            }
        );
    }
}
