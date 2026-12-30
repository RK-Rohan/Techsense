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
        if ($transaction && ! in_array($transaction->type, ['sell', 'purchase', 'purchase_order', 'sell_return', 'purchase_return', 'expense'], true)) {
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
            function () use ($event, $payment, $transaction) {
                if (! empty($event->isDeleted)) {
                    $journals = new \Modules\Accounting\Utils\BalancedJournalService();
                    foreach (['payment', 'advance'] as $purpose) {
                        $journals->remove(
                            $payment->business_id, 'transaction_payment', $payment->id, $purpose,
                            $payment->paid_on ?: now(), $payment->created_by, 'Payment deleted.'
                        );
                    }
                    if ($transaction && $transaction->type === 'purchase_order') {
                        $this->repostLinkedPurchaseReceipts($transaction);
                    }
                    return true;
                }
                $result = (new \Modules\Accounting\Utils\OperationalPostingService())->payment($payment);
                if ($transaction && $transaction->type === 'purchase_order') {
                    $this->repostLinkedPurchaseReceipts($transaction);
                }
                if (! $result && ! $payment->transaction && (! $payment->is_advance || empty($payment->payment_for))) {
                    throw new \DomainException('Payment is not linked to a supported invoice or a valid advance contact.');
                }
                return $result;
            }
        );
    }

    private function repostLinkedPurchaseReceipts(\App\Transaction $purchaseOrder)
    {
        $purchaseIds = \App\Transaction::where('business_id', $purchaseOrder->business_id)
            ->where('type', 'purchase')->where('status', 'received')
            ->where('purchase_order_ids', 'like', '%'.$purchaseOrder->id.'%')
            ->orderBy('transaction_date')->orderBy('id')->get(['id', 'purchase_order_ids'])
            ->filter(function ($purchase) use ($purchaseOrder) {
                return in_array((int) $purchaseOrder->id, array_map('intval', $purchase->purchase_order_ids ?: []), true);
            });

        $posting = new \Modules\Accounting\Utils\OperationalPostingService();
        $problems = new \Modules\Accounting\Utils\JournalProblemService();
        foreach ($purchaseIds as $purchaseRow) {
            $purchase = \App\Transaction::where('business_id', $purchaseOrder->business_id)->find($purchaseRow->id);
            if (! $purchase) continue;
            $problems->run(
                $purchase->business_id,
                'transaction',
                $purchase->id,
                'purchase_receipt',
                $purchase->ref_no ?: 'Purchase '.$purchase->id,
                function () use ($posting, $purchase) { return $posting->purchase($purchase); }
            );
        }
    }
}
