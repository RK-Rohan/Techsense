<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PurchaseShippingPayment extends Model
{
    protected $table = 'purchase_shipping_payments';
    protected $guarded = ['id'];

    protected static function booted()
    {
        static::saved(function (self $payment) {
            (new \Modules\Accounting\Utils\JournalProblemService())->run(
                $payment->business_id, 'purchase_shipping_payment', $payment->id, 'shipping_payment',
                'Shipping payment '.$payment->id,
                function () use ($payment) {
                    return (new \Modules\Accounting\Utils\OperationalPostingService())->shippingPayment($payment);
                }
            );
        });

        static::deleted(function (self $payment) {
            (new \Modules\Accounting\Utils\JournalProblemService())->run(
                $payment->business_id, 'purchase_shipping_payment', $payment->id, 'shipping_payment',
                'Shipping payment '.$payment->id,
                function () use ($payment) {
                    return (new \Modules\Accounting\Utils\OperationalPostingService())->shippingPayment($payment, true);
                }
            );
        });
    }

    public function purchase()
    {
        return $this->belongsTo(\App\Transaction::class, 'transaction_id');
    }

    public function shippingLine()
    {
        return $this->belongsTo(\App\ShippingLine::class, 'shipping_line_id');
    }
}
