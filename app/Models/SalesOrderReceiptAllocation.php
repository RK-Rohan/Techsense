<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class SalesOrderReceiptAllocation extends Model
{
    protected $table = 'sales_order_receipt_allocations';

    protected $guarded = ['id'];

    public function salesOrderLine()
    {
        return $this->belongsTo(\App\TransactionSellLine::class, 'sales_order_line_id');
    }

    public function receiptLine()
    {
        return $this->belongsTo(\App\PurchaseLine::class, 'purchase_receipt_line_id');
    }
}
