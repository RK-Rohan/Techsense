<?php

namespace App\Utils;

use App\Models\SalesOrderReceiptAllocation;
use App\Transaction;
use App\TransactionSellLine;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalesOrderFulfillmentUtil
{
    /** Convert a quotation or ordinary draft into one Sales Order, idempotently. */
    public function convertSourceTransaction($source, $userId)
    {
        return DB::transaction(function () use ($source, $userId) {
            $source = Transaction::where('business_id', $source->business_id)
                ->where('type', 'sell')->where('status', 'draft')
                ->where(function ($query) {
                    $query->where('is_quotation', 1)
                        ->orWhere(function ($draft) {
                            $draft->where('is_quotation', 0)->whereNull('sub_status');
                        })->orWhere(function ($proforma) {
                            $proforma->where('is_quotation', 0)->where('sub_status', 'proforma');
                        });
                })
                ->lockForUpdate()->findOrFail($source->id);

            $source->loadMissing(['sell_lines', 'tcTransactions']);

            $existing = Transaction::where('business_id', $source->business_id)
                ->where('type', 'sales_order')
                ->where(function ($query) use ($source) {
                    $query->where('source_transaction_id', $source->id);
                    if ((int) $source->is_quotation === 1) {
                        $query->orWhere('source_quotation_id', $source->id);
                    }
                })->first();
            if ($existing) {
                return $existing;
            }

            $order = $source->replicate();
            $order->type = 'sales_order';
            $order->status = 'ordered';
            $order->is_quotation = 0;
            $order->sub_status = null;
            $order->invoice_no = app(TransactionUtil::class)->getInvoiceNumber(
                $source->business_id, 'draft', $source->location_id, null, 'sales_order'
            );
            $order->source_transaction_id = $source->id;
            $order->source_quotation_id = (int) $source->is_quotation === 1 ? $source->id : null;
            $order->receipt_fulfillment_enabled = true;
            $order->created_by = $userId;
            $order->payment_status = null;
            $order->save();

            foreach ($source->sell_lines as $sourceLine) {
                $line = $sourceLine->replicate();
                $line->transaction_id = $order->id;
                $line->so_line_id = null;
                $line->so_quantity_invoiced = 0;
                $line->save();
            }

            foreach ($source->tcTransactions as $term) {
                $copiedTerm = $order->tcTransactions()->make();
                $copiedTerm->tc_id = $term->tc_id;
                $copiedTerm->save();
            }

            return $order;
        });
    }

    /** Backward-compatible method name used by existing quotation links. */
    public function convertQuotation($quotation, $userId)
    {
        return $this->convertSourceTransaction($quotation, $userId);
    }

    /** Make received quantity eligible only where a PO line explicitly maps to this SO line. */
    public function allocateReceivedPurchase($receipt, $userId)
    {
        if ($receipt->type !== 'purchase' || $receipt->status !== 'received') {
            return;
        }

        foreach ($receipt->purchase_lines as $receiptLine) {
            if (empty($receiptLine->purchase_order_line_id)) {
                continue;
            }

            $purchaseOrderLine = $receiptLine->purchase_order_line;
            if (!$purchaseOrderLine || !$purchaseOrderLine->transaction ||
                $purchaseOrderLine->transaction->type !== 'purchase_order' ||
                (int) $purchaseOrderLine->transaction->business_id !== (int) $receipt->business_id ||
                (int) $purchaseOrderLine->transaction->location_id !== (int) $receipt->location_id) {
                continue;
            }
            $salesOrderLineId = $purchaseOrderLine->sales_order_line_id ?? null;
            if (empty($salesOrderLineId)) {
                continue;
            }

            $salesLine = TransactionSellLine::where('id', $salesOrderLineId)->first();
            $salesOrder = $salesLine ? Transaction::where('id', $salesLine->transaction_id)
                ->where('business_id', $receipt->business_id)->where('type', 'sales_order')
                ->where('receipt_fulfillment_enabled', 1)->first() : null;

            if (! $salesOrder || $salesOrder->location_id != $receipt->location_id ||
                $salesLine->product_id != $receiptLine->product_id || $salesLine->variation_id != $receiptLine->variation_id) {
                continue;
            }

            DB::transaction(function () use ($receipt, $receiptLine, $purchaseOrderLine, $salesLine, $salesOrder, $userId) {
                $lockedLine = TransactionSellLine::whereKey($salesLine->id)->lockForUpdate()->first();
                $existing = SalesOrderReceiptAllocation::where('purchase_receipt_line_id', $receiptLine->id)
                    ->where('sales_order_line_id', $lockedLine->id)->lockForUpdate()->first();
                $alreadyAllocated = (float) SalesOrderReceiptAllocation::where('sales_order_line_id', $lockedLine->id)
                    ->sum('allocated_quantity');
                $availableOrderQty = max(0, (float) $lockedLine->quantity - $alreadyAllocated);
                $receivedQuantity = max(0, (float) $receiptLine->quantity - (float) $receiptLine->quantity_returned);
                $newAllocation = min($receivedQuantity, $availableOrderQty + (float) ($existing->allocated_quantity ?? 0));
                if ($newAllocation < (float) ($existing->invoiced_quantity ?? 0)) {
                    throw ValidationException::withMessages(['receipt' => 'This receipt quantity is already consumed by an invoice and cannot be reduced.']);
                }

                SalesOrderReceiptAllocation::updateOrCreate(
                    ['purchase_receipt_line_id' => $receiptLine->id, 'sales_order_line_id' => $lockedLine->id],
                    [
                        'business_id' => $receipt->business_id,
                        'sales_order_id' => $salesOrder->id,
                        'purchase_order_line_id' => $purchaseOrderLine->id,
                        'purchase_receipt_id' => $receipt->id,
                        'allocated_quantity' => $newAllocation,
                        'created_by' => $userId,
                    ]
                );
            });
        }
    }

    public function quantitiesForOrder(Transaction $order)
    {
        $lines = $order->sell_lines()->whereNull('parent_sell_line_id')->with(['product.unit', 'variations'])->get();
        return $lines->map(function ($line) use ($order) {
            $allocated = (float) SalesOrderReceiptAllocation::where('sales_order_line_id', $line->id)->sum('allocated_quantity');
            $consumed = (float) SalesOrderReceiptAllocation::where('sales_order_line_id', $line->id)->sum('invoiced_quantity');
            $invoiced = (float) $line->so_quantity_invoiced;
            $line->fulfillment = [
                'purchased' => (float) \App\PurchaseLine::where('sales_order_line_id', $line->id)->sum('quantity'),
                'received' => $allocated,
                'reserved' => max(0, $allocated - $consumed),
                'available' => min(max(0, (float) $line->quantity - $invoiced), max(0, $allocated - $consumed)),
                'invoiced' => $invoiced,
                'delivered' => $this->deliveredQuantity($order->id, $line->id),
            ];
            $line->fulfillment['pending_receipt'] = max(0, $line->fulfillment['purchased'] - $line->fulfillment['received']);
            $line->fulfillment['pending_invoice'] = max(0, (float) $line->quantity - $invoiced);
            $line->fulfillment['pending_delivery'] = max(0, $invoiced - $line->fulfillment['delivered']);
            return $line;
        });
    }

    private function deliveredQuantity($orderId, $lineId)
    {
        return (float) DB::table('sales_order_deliveries')->where('sales_order_id', $orderId)
            ->whereIn('invoice_line_id', TransactionSellLine::where('so_line_id', $lineId)->select('id'))->sum('quantity');
    }

    /** Lock and verify receipt allocations for a finalized child invoice. */
    public function consumeAllocations(Transaction $order, array $requestedQuantities, $receiptId = null)
    {
        foreach ($requestedQuantities as $lineId => $quantity) {
            $line = TransactionSellLine::where('id', $lineId)->where('transaction_id', $order->id)->lockForUpdate()->first();
            if (! $line) {
                throw ValidationException::withMessages(['products' => 'A selected line does not belong to this Sales Order.']);
            }
            $quantity = (float) $quantity;
            $rows = SalesOrderReceiptAllocation::where('sales_order_line_id', $line->id)
                ->when($receiptId, function ($query) use ($receiptId) { $query->where('purchase_receipt_id', $receiptId); })
                ->whereColumn('allocated_quantity', '>', 'invoiced_quantity')->orderBy('id')->lockForUpdate()->get();
            $eligible = min(max(0, (float) $line->quantity - (float) $line->so_quantity_invoiced),
                $rows->sum(function ($row) { return (float) $row->allocated_quantity - (float) $row->invoiced_quantity; }));
            if ($quantity <= 0 || $quantity > $eligible + 0.00001) {
                throw ValidationException::withMessages(['products' => 'Invoice quantity exceeds the received quantity allocated to this Sales Order.']);
            }
        }
    }

    public function recordInvoiceConsumption(Transaction $order, Transaction $invoice, $receiptId = null)
    {
        foreach ($invoice->sell_lines as $invoiceLine) {
            if (empty($invoiceLine->so_line_id)) {
                continue;
            }
            $remaining = (float) $invoiceLine->quantity;
            $allocations = SalesOrderReceiptAllocation::where('sales_order_line_id', $invoiceLine->so_line_id)
                ->when($receiptId, function ($query) use ($receiptId) { $query->where('purchase_receipt_id', $receiptId); })
                ->whereColumn('allocated_quantity', '>', 'invoiced_quantity')->orderBy('id')->lockForUpdate()->get();
            foreach ($allocations as $allocation) {
                $use = min($remaining, (float) $allocation->allocated_quantity - (float) $allocation->invoiced_quantity);
                if ($use <= 0) {
                    continue;
                }
                $allocation->invoiced_quantity = (float) $allocation->invoiced_quantity + $use;
                $allocation->save();
                $remaining -= $use;
                if ($remaining <= 0.00001) {
                    break;
                }
            }
            if ($remaining > 0.00001) {
                throw ValidationException::withMessages(['products' => 'Receipt allocation changed during invoice creation. Please retry.']);
            }
        }
    }
}
