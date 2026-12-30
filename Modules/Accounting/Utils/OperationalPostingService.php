<?php

namespace Modules\Accounting\Utils;

use App\Transaction;
use App\TransactionPayment;
use App\Models\InvestmentTransaction;
use App\Models\PurchaseShippingPayment;
use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountingAccount;

/** Default operational journal rules for sales, purchases, payments and expenses. */
class OperationalPostingService
{
    protected $journals;
    protected $ledgers;

    public function __construct(BalancedJournalService $journals = null, AccountingLedgerResolver $ledgers = null)
    {
        $this->journals = $journals ?: new BalancedJournalService();
        $this->ledgers = $ledgers ?: new AccountingLedgerResolver();
    }

    public function sell(Transaction $transaction)
    {
        if ($transaction->type !== 'sell' || $transaction->status !== 'final') {
            $this->journals->remove($transaction->business_id, 'transaction', $transaction->id, 'sales_invoice', $transaction->transaction_date ?: now(), $transaction->created_by, 'Sales is no longer final.');
            $this->journals->remove($transaction->business_id, 'transaction', $transaction->id, 'delivery_cogs', $transaction->transaction_date ?: now(), $transaction->created_by, 'Sales is no longer final.');
            return null;
        }

        $businessId = $transaction->business_id;
        if ((float) $transaction->final_total <= 0) {
            throw new \DomainException('Sales invoice total must be greater than zero before a journal can be posted.');
        }
        $customer = $this->ledgers->customer($businessId, $transaction->contact_id);
        $revenue = $this->ledgers->byCode($businessId, '4001');
        $orderVat = round((float) $transaction->tax_amount, 4, PHP_ROUND_HALF_UP);
        $sellLines = $transaction->sell_lines()->whereNull('parent_sell_line_id')->get(['quantity', 'item_tax', 'tax_id']);
        $itemVat = round((float) $sellLines->sum(function ($line) { return (float) $line->quantity * (float) $line->item_tax; }), 4, PHP_ROUND_HALF_UP);
        if ($orderVat > 0 && empty($transaction->tax_id)) {
            throw new \DomainException('Invoice has a VAT amount but no selected VAT rule.');
        }
        if ($itemVat > 0 && empty($transaction->item_tax_rate_id) && $sellLines->contains(function ($line) {
            return (float) $line->item_tax > 0 && empty($line->tax_id);
        })) {
            throw new \DomainException('Invoice has an item charge without a selected tax rule; Item Tax cannot be classified safely.');
        }
        $vatAmount = round($orderVat + $itemVat, 4, PHP_ROUND_HALF_UP);
        $vat = $vatAmount > 0 ? $this->ledgers->byCode($businessId, '2120') : null;
        $grandTotal = round((float) $transaction->final_total, 4, PHP_ROUND_HALF_UP);
        $discountAmount = round((float) $transaction->discount_amount, 4, PHP_ROUND_HALF_UP);
        if ($transaction->discount_type === 'percentage') {
            $discountAmount = round((float) $transaction->total_before_tax * $discountAmount / 100, 4, PHP_ROUND_HALF_UP);
        }
        $revenueAmount = round($grandTotal + $discountAmount - $vatAmount, 4, PHP_ROUND_HALF_UP);
        if ($revenueAmount < 0) {
            throw new \DomainException('Sales tax amounts exceed the invoice total.');
        }

        $lines = [
            ['accounting_account_id' => $customer->id, 'amount' => $grandTotal, 'type' => 'debit', 'subledger_type' => 'customer_company', 'subledger_id' => $customer->source_id],
            ['accounting_account_id' => $revenue->id, 'amount' => $revenueAmount, 'type' => 'credit'],
        ];
        if ($discountAmount > 0) {
            $discount = $this->ledgers->byCode($businessId, '4004');
            $lines[] = ['accounting_account_id' => $discount->id, 'amount' => $discountAmount, 'type' => 'debit'];
        }
        if ($vatAmount > 0) {
            $lines[] = ['accounting_account_id' => $vat->id, 'amount' => $vatAmount, 'type' => 'credit'];
        }

        $journalId = $this->journals->post($businessId, 'transaction', $transaction->id, 'sales_invoice', $transaction->transaction_date ?: now(), $transaction->created_by, $lines, 'Sales invoice '.$transaction->invoice_no);
        $this->postDeliveryCost($transaction);

        return $journalId;
    }

    public function sellReturn(Transaction $transaction, $isDeleted = false)
    {
        $businessId = $transaction->business_id;
        $purpose = 'sales_return';
        if ($isDeleted) {
            $removed = $this->journals->remove($businessId, 'transaction', $transaction->id, $purpose, $transaction->transaction_date ?: now(), $transaction->created_by, 'Sales return deleted.');
            $this->journals->remove($businessId, 'transaction', $transaction->id, 'sales_return_cost', $transaction->transaction_date ?: now(), $transaction->created_by, 'Sales return deleted.');
            return $removed;
        }

        $parent = $transaction->return_parent ?: Transaction::where('business_id', $businessId)->findOrFail($transaction->return_parent_id);
        $total = round((float) $transaction->final_total, 4, PHP_ROUND_HALF_UP);
        if ($total <= 0) throw new \DomainException('Sales return amount must be greater than zero.');
        $ratio = (float) $parent->final_total > 0 ? min($total / (float) $parent->final_total, 1) : 0;
        $parentItemVat = (float) $parent->item_tax_amount;
        if ($parentItemVat <= 0) {
            $parentItemVat = (float) $parent->sell_lines()->whereNull('parent_sell_line_id')
                ->selectRaw('COALESCE(SUM(quantity * item_tax), 0) as item_tax_total')->value('item_tax_total');
        }
        if ((float) $parent->tax_amount > 0 && empty($parent->tax_id)) {
            throw new \DomainException('Original invoice has a VAT amount but no selected VAT rule; return cannot be classified safely.');
        }
        if ($parentItemVat > 0 && empty($parent->item_tax_rate_id) && $parent->sell_lines()->whereNull('parent_sell_line_id')->where('item_tax', '>', 0)->whereNull('tax_id')->exists()) {
            throw new \DomainException('Original invoice has an item charge without a selected tax rule; return cannot be classified safely.');
        }
        $vatAmount = round(((float) $parent->tax_amount + $parentItemVat) * $ratio, 4, PHP_ROUND_HALF_UP);
        $salesReturns = $this->ledgers->byCode($businessId, '4003');
        $contactId = $transaction->contact_id ?: $parent->contact_id;
        $customer = $this->ledgers->customer($businessId, $contactId);
        $lines = [
            ['accounting_account_id' => $salesReturns->id, 'amount' => max($total - $vatAmount, 0), 'type' => 'debit'],
            ['accounting_account_id' => $customer->id, 'amount' => $total, 'type' => 'credit', 'subledger_type' => 'customer_company', 'subledger_id' => $customer->source_id],
        ];
        if ($vatAmount > 0) {
            $lines[] = ['accounting_account_id' => $this->ledgers->byCode($businessId, '2120')->id, 'amount' => $vatAmount, 'type' => 'debit'];
        }
        $journal = $this->journals->post($businessId, 'transaction', $transaction->id, $purpose, $transaction->transaction_date ?: now(), $transaction->created_by, $lines, 'Sales return '.$transaction->invoice_no);

        $this->postReturnedCost($transaction, $parent);
        return $journal;
    }

    protected function postReturnedCost(Transaction $return, Transaction $parent)
    {
        $businessId = $return->business_id;
        if (! DB::getSchemaBuilder()->hasTable('transaction_sell_lines_purchase_lines')
            || ! DB::getSchemaBuilder()->hasColumn('transaction_sell_lines_purchase_lines', 'qty_returned')) {
            return null;
        }
        $costs = DB::table('transaction_sell_lines_purchase_lines as tspl')
            ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tspl.sell_line_id')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tspl.purchase_line_id')
            ->join('transactions as purchase', 'purchase.id', '=', 'pl.transaction_id')
            ->where('tsl.transaction_id', $parent->id)
            ->where('purchase.business_id', $businessId)
            ->where('purchase.type', 'purchase')
            ->selectRaw('COALESCE(SUM(tspl.quantity * pl.purchase_price), 0) as sold_product_cost')
            ->selectRaw('COALESCE(SUM(tspl.quantity * (COALESCE((SELECT SUM(psa.amount) FROM purchase_shipping_allocations psa WHERE psa.transaction_id = purchase.id), purchase.shipping_charges) / NULLIF((SELECT SUM(pl2.quantity) FROM purchase_lines pl2 WHERE pl2.transaction_id = purchase.id), 0))), 0) as sold_carriage_cost')
            ->selectRaw('COALESCE(SUM(tspl.qty_returned * pl.purchase_price), 0) as returned_product_cost')
            ->selectRaw('COALESCE(SUM(tspl.qty_returned * (COALESCE((SELECT SUM(psa.amount) FROM purchase_shipping_allocations psa WHERE psa.transaction_id = purchase.id), purchase.shipping_charges) / NULLIF((SELECT SUM(pl2.quantity) FROM purchase_lines pl2 WHERE pl2.transaction_id = purchase.id), 0))), 0) as returned_carriage_cost')
            ->first();

        $allReturns = Transaction::where('business_id', $businessId)->where('type', 'sell_return')->where('return_parent_id', $parent->id)->get(['id', 'final_total']);
        $allReturnTotal = (float) $allReturns->sum('final_total');
        $ratio = $allReturnTotal > 0 ? min((float) $return->final_total / $allReturnTotal, 1) : 0;
        $productCost = round((float) $costs->returned_product_cost * $ratio, 4, PHP_ROUND_HALF_UP);
        $carriageCost = round((float) $costs->returned_carriage_cost * $ratio, 4, PHP_ROUND_HALF_UP);
        $total = round($productCost + $carriageCost, 4, PHP_ROUND_HALF_UP);
        if ($total <= 0) {
            return $this->journals->remove($businessId, 'transaction', $return->id, 'sales_return_cost', $return->transaction_date ?: now(), $return->created_by, 'No returned delivery cost remains.');
        }

        $cogs = $this->ledgers->ensureLeafUnder($businessId, $this->ledgers->control($businessId, '5110', 'cost of goods sold', 'cost_of_goods_sold'), 'Cost of Goods Sold (Delivered)');
        $lines = [
            ['accounting_account_id' => $this->ledgers->purchaseProductAccount($businessId)->id, 'amount' => $productCost, 'type' => 'debit'],
            ['accounting_account_id' => $this->ledgers->byCode($businessId, '5004')->id, 'amount' => $carriageCost, 'type' => 'debit'],
            ['accounting_account_id' => $cogs->id, 'amount' => $total, 'type' => 'credit'],
        ];

        return $this->journals->post($businessId, 'transaction', $return->id, 'sales_return_cost', $return->transaction_date ?: now(), $return->created_by, $lines, 'Returned goods cost '.$return->invoice_no);
    }

    protected function postDeliveryCost(Transaction $transaction)
    {
        $businessId = $transaction->business_id;
        if (! DB::getSchemaBuilder()->hasTable('transaction_sell_lines_purchase_lines')) {
            return null;
        }
        $hasSalesOrderLines = DB::getSchemaBuilder()->hasTable('sales_order_deliveries')
            && DB::table('transaction_sell_lines')->where('transaction_id', $transaction->id)->whereNotNull('so_line_id')->exists();
        if ($hasSalesOrderLines) {
            $costs = $this->salesOrderDeliveredCost($transaction);
        } else {
            $costs = DB::table('transaction_sell_lines_purchase_lines as tspl')
                ->join('transaction_sell_lines as tsl', 'tsl.id', '=', 'tspl.sell_line_id')
                ->join('purchase_lines as pl', 'pl.id', '=', 'tspl.purchase_line_id')
                ->join('transactions as purchase', 'purchase.id', '=', 'pl.transaction_id')
                ->where('tsl.transaction_id', $transaction->id)
                ->where('purchase.business_id', $businessId)
                ->where('purchase.type', 'purchase')
                ->where('purchase.status', 'received')
                ->selectRaw('COALESCE(SUM(tspl.quantity * pl.purchase_price), 0) as product_cost')
                ->selectRaw('COALESCE(SUM(tspl.quantity * (COALESCE((SELECT SUM(psa.amount) FROM purchase_shipping_allocations psa WHERE psa.transaction_id = purchase.id), purchase.shipping_charges) / NULLIF((SELECT SUM(pl2.quantity) FROM purchase_lines pl2 WHERE pl2.transaction_id = purchase.id), 0))), 0) as carriage_cost')
                ->first();
        }

        $productCost = round((float) $costs->product_cost, 4, PHP_ROUND_HALF_UP);
        $carriageCost = round((float) $costs->carriage_cost, 4, PHP_ROUND_HALF_UP);
        $totalCost = round($productCost + $carriageCost, 4, PHP_ROUND_HALF_UP);
        if ($totalCost <= 0) {
            if ($hasSalesOrderLines && DB::table('sales_order_deliveries')->where('invoice_id', $transaction->id)->exists()) {
                throw new \DomainException('Delivered quantity has no linked received purchase cost; delivery COGS cannot be posted safely.');
            }
            $this->journals->remove($businessId, 'transaction', $transaction->id, 'delivery_cogs', $transaction->transaction_date ?: now(), $transaction->created_by, 'No mapped purchase cost remains.');
            return null;
        }

        $cogsParent = $this->ledgers->control($businessId, '5110', 'cost of goods sold', 'cost_of_goods_sold');
        $cogs = $this->ledgers->ensureLeafUnder($businessId, $cogsParent, 'Cost of Goods Sold (Delivered)');
        $productAccount = $this->ledgers->purchaseProductAccount($businessId);
        $carriage = $this->ledgers->byCode($businessId, '5004');
        $lines = [
            ['accounting_account_id' => $cogs->id, 'amount' => $totalCost, 'type' => 'debit'],
            ['accounting_account_id' => $productAccount->id, 'amount' => $productCost, 'type' => 'credit'],
            ['accounting_account_id' => $carriage->id, 'amount' => $carriageCost, 'type' => 'credit'],
        ];

        return $this->journals->post($businessId, 'transaction', $transaction->id, 'delivery_cogs', $transaction->transaction_date ?: now(), $transaction->created_by, $lines, 'Delivered goods cost for invoice '.$transaction->invoice_no);
    }

    protected function salesOrderDeliveredCost(Transaction $transaction)
    {
        $shipping = DB::table('purchase_shipping_allocations')->select('transaction_id')
            ->selectRaw('SUM(amount) as shipping_total')->groupBy('transaction_id');
        $purchaseQuantities = DB::table('purchase_lines')->select('transaction_id')
            ->selectRaw('SUM(quantity) as purchase_quantity')->groupBy('transaction_id');
        $unitCosts = DB::table('transaction_sell_lines_purchase_lines as tspl')
            ->join('purchase_lines as pl', 'pl.id', '=', 'tspl.purchase_line_id')
            ->join('transactions as purchase', 'purchase.id', '=', 'pl.transaction_id')
            ->leftJoinSub($shipping, 'shipping_totals', function ($join) {
                $join->on('shipping_totals.transaction_id', '=', 'purchase.id');
            })
            ->leftJoinSub($purchaseQuantities, 'purchase_quantities', function ($join) {
                $join->on('purchase_quantities.transaction_id', '=', 'purchase.id');
            })
            ->where('purchase.business_id', $transaction->business_id)
            ->where('purchase.type', 'purchase')->where('purchase.status', 'received')
            ->groupBy('tspl.sell_line_id')
            ->select('tspl.sell_line_id')
            ->selectRaw('SUM(tspl.quantity * pl.purchase_price) / NULLIF(SUM(tspl.quantity), 0) as product_unit_cost')
            ->selectRaw('SUM(tspl.quantity * COALESCE(shipping_totals.shipping_total, purchase.shipping_charges) / NULLIF(purchase_quantities.purchase_quantity, 0)) / NULLIF(SUM(tspl.quantity), 0) as carriage_unit_cost');

        return DB::table('sales_order_deliveries as delivery')
            ->joinSub($unitCosts, 'unit_costs', function ($join) {
                $join->on('unit_costs.sell_line_id', '=', 'delivery.invoice_line_id');
            })
            ->where('delivery.business_id', $transaction->business_id)
            ->where('delivery.invoice_id', $transaction->id)
            ->selectRaw('COALESCE(SUM(delivery.quantity * unit_costs.product_unit_cost), 0) as product_cost')
            ->selectRaw('COALESCE(SUM(delivery.quantity * unit_costs.carriage_unit_cost), 0) as carriage_cost')
            ->first();
    }

    public function purchase(Transaction $transaction)
    {
        if ($transaction->type !== 'purchase' || $transaction->status !== 'received') {
            $this->journals->remove($transaction->business_id, 'transaction', $transaction->id, 'purchase_receipt', $transaction->transaction_date ?: now(), $transaction->created_by, 'Purchase is no longer received.');
            return null;
        }

        $businessId = $transaction->business_id;
        if ((float) $transaction->final_total <= 0) {
            throw new \DomainException('Received purchase total must be greater than zero before a journal can be posted.');
        }
        $supplier = $this->ledgers->supplier($businessId, $transaction->contact_id);
        $purchases = $this->ledgers->purchaseProductAccount($businessId);
        $carriage = $this->ledgers->byCode($businessId, '5004');
        $productBase = round((float) $transaction->purchase_lines()->selectRaw('COALESCE(SUM(quantity * purchase_price), 0) as product_total')->value('product_total'), 4, PHP_ROUND_HALF_UP);
        $lineVat = round((float) $transaction->purchase_lines()->selectRaw('COALESCE(SUM(quantity * item_tax), 0) as item_tax_total')->value('item_tax_total'), 4, PHP_ROUND_HALF_UP);
        $orderVat = round((float) $transaction->tax_amount, 4, PHP_ROUND_HALF_UP);
        if ($orderVat > 0 && empty($transaction->tax_id)) {
            throw new \DomainException('Purchase has a VAT amount but no selected VAT rule.');
        }
        if ($lineVat > 0 && empty($transaction->item_tax_rate_id) && $transaction->purchase_lines()->where('item_tax', '>', 0)->whereNull('tax_id')->exists()) {
            throw new \DomainException('Purchase has an item charge without a selected tax rule; Item Tax cannot be classified safely.');
        }

        $allocations = DB::table('purchase_shipping_allocations')->where('transaction_id', $transaction->id)->get();
        if ($allocations->isEmpty() && (float) $transaction->shipping_charges > 0) {
            $shippingIds = $transaction->shipping_line_ids ?: ($transaction->shipping_line_id ? [$transaction->shipping_line_id] : []);
            if (count($shippingIds) === 1) {
                $allocations = collect([(object) ['shipping_line_id' => $shippingIds[0], 'amount' => $transaction->shipping_charges]]);
            } elseif (count($shippingIds) > 1) {
                throw new \DomainException('Allocate the purchase shipping charge to each selected carrier before posting.');
            } else {
                throw new \DomainException('A purchase with shipping charges requires a shipping company.');
            }
        }

        $shippingTotal = round((float) $allocations->sum('amount'), 4, PHP_ROUND_HALF_UP);
        if (abs($shippingTotal - (float) $transaction->shipping_charges) >= 0.00005) {
            throw new \DomainException('Carrier allocations must equal the purchase shipping total.');
        }

        $taxTotal = round($lineVat + $orderVat, 4, PHP_ROUND_HALF_UP);
        $inputVat = $taxTotal > 0 ? $this->ledgers->byCode($businessId, '1403') : null;
        $advance = round((float) TransactionPayment::where('transaction_id', $transaction->id)->where('is_advance', 1)->where('is_return', 0)->sum('amount'), 4, PHP_ROUND_HALF_UP);
        $purchaseOrderIds = array_values(array_filter(array_map('intval', $transaction->purchase_order_ids ?: [])));
        if ($purchaseOrderIds) {
            $advance += round((float) TransactionPayment::whereIn('transaction_id', $purchaseOrderIds)
                ->where('is_advance', 1)->where('is_return', 0)->sum('amount'), 4, PHP_ROUND_HALF_UP);

            // Avoid using the same PO advance on multiple partial receipts.
            $candidateReceiptQuery = Transaction::where('business_id', $businessId)->where('type', 'purchase')->where('id', '!=', $transaction->id);
            $candidateReceiptQuery->where(function ($query) use ($transaction) {
                $query->whereDate('transaction_date', '<', $transaction->transaction_date)
                    ->orWhere(function ($sameDate) use ($transaction) {
                        $sameDate->whereDate('transaction_date', '=', $transaction->transaction_date)
                            ->where('id', '<', $transaction->id);
                    });
            });
            $candidateReceiptQuery->where(function ($query) use ($purchaseOrderIds) {
                foreach ($purchaseOrderIds as $purchaseOrderId) {
                    $query->orWhere('purchase_order_ids', 'like', '%'.$purchaseOrderId.'%');
                }
            });
            $priorReceiptIds = $candidateReceiptQuery->get(['id', 'purchase_order_ids'])
                ->filter(function ($receipt) use ($purchaseOrderIds) {
                    return (bool) array_intersect($purchaseOrderIds, array_map('intval', $receipt->purchase_order_ids ?: []));
                })->pluck('id');
            if ($priorReceiptIds->isNotEmpty()) {
                $sources = DB::table('accounting_journal_sources')->where('business_id', $businessId)
                    ->where('source_type', 'transaction')->where('purpose', 'purchase_receipt')
                    ->whereIn('source_id', $priorReceiptIds)->whereNotNull('current_mapping_id')
                    ->pluck('current_mapping_id');
                if ($sources->isNotEmpty()) {
                    $advanceParent = $this->ledgers->control($businessId, '1400', 'advance', 'asset');
                    $advanceLedger = $this->ledgers->subledger($businessId, $advanceParent, 'supplier_advance', $transaction->contact_id, $supplier->name);
                    $advance -= round((float) \Modules\Accounting\Entities\AccountingAccountsTransaction::whereIn('acc_trans_mapping_id', $sources)
                        ->where('accounting_account_id', $advanceLedger->id)->where('type', 'credit')->sum('amount'), 4, PHP_ROUND_HALF_UP);
                }
            }
        }
        $advance = max($advance, 0);
        $advanceApplied = min($advance, round($productBase + $taxTotal, 4, PHP_ROUND_HALF_UP));
        $supplierDue = round($productBase + $taxTotal - $advanceApplied, 4, PHP_ROUND_HALF_UP);

        $lines = [
            ['accounting_account_id' => $purchases->id, 'amount' => $productBase, 'type' => 'debit'],
        ];
        if ($taxTotal > 0) {
            $lines[] = ['accounting_account_id' => $inputVat->id, 'amount' => $taxTotal, 'type' => 'debit'];
        }
        if ($shippingTotal > 0) {
            $lines[] = ['accounting_account_id' => $carriage->id, 'amount' => $shippingTotal, 'type' => 'debit'];
        }
        if ($advanceApplied > 0) {
            $supplierAdvanceParent = $this->ledgers->control($businessId, '1400', 'advance', 'asset');
            $supplierAdvance = $this->ledgers->subledger($businessId, $supplierAdvanceParent, 'supplier_advance', $transaction->contact_id, $supplier->name);
            $lines[] = ['accounting_account_id' => $supplierAdvance->id, 'amount' => $advanceApplied, 'type' => 'credit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id];
        }
        if ($supplierDue > 0) {
            $lines[] = ['accounting_account_id' => $supplier->id, 'amount' => $supplierDue, 'type' => 'credit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id];
        }
        foreach ($allocations as $allocation) {
            $amount = round((float) $allocation->amount, 4, PHP_ROUND_HALF_UP);
            if ($amount <= 0) {
                continue;
            }
            $carrier = $this->ledgers->carrier($businessId, $allocation->shipping_line_id);
            $lines[] = ['accounting_account_id' => $carrier->id, 'amount' => $amount, 'type' => 'credit', 'subledger_type' => 'shipping_line', 'subledger_id' => $allocation->shipping_line_id];
        }

        $other = round((float) $transaction->final_total - $productBase - $taxTotal - $shippingTotal, 4, PHP_ROUND_HALF_UP);
        if ($other > 0) {
            $otherAccount = $this->ledgers->ensureLeafUnder($businessId, $this->ledgers->control($businessId, '6200', 'administrative', 'expenses'), 'Purchase Additional Charges');
            $lines[] = ['accounting_account_id' => $otherAccount->id, 'amount' => $other, 'type' => 'debit'];
            $lines[] = ['accounting_account_id' => $supplier->id, 'amount' => $other, 'type' => 'credit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id];
        } elseif ($other < 0) {
            $lines[] = ['accounting_account_id' => $purchases->id, 'amount' => abs($other), 'type' => 'credit'];
            $lines[] = ['accounting_account_id' => $supplier->id, 'amount' => abs($other), 'type' => 'debit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id];
        }

        return $this->journals->post($businessId, 'transaction', $transaction->id, 'purchase_receipt', $transaction->transaction_date ?: now(), $transaction->created_by, $lines, 'Purchase receipt '.$transaction->ref_no);
    }

    public function purchaseReturn(Transaction $transaction, $isDeleted = false)
    {
        $businessId = $transaction->business_id;
        $purpose = 'purchase_return';
        if ($isDeleted) {
            return $this->journals->remove($businessId, 'transaction', $transaction->id, $purpose, $transaction->transaction_date ?: now(), $transaction->created_by, 'Purchase return deleted.');
        }

        $supplier = $this->ledgers->supplier($businessId, $transaction->contact_id);
        $purchase = $this->ledgers->purchaseProductAccount($businessId);
        $total = round((float) $transaction->final_total, 4, PHP_ROUND_HALF_UP);
        if ($total <= 0) throw new \DomainException('Purchase return amount must be greater than zero.');
        $tax = min(round((float) $transaction->tax_amount, 4, PHP_ROUND_HALF_UP), $total);
        if ($tax > 0 && empty($transaction->tax_id)) {
            throw new \DomainException('Purchase return has a VAT amount but no selected VAT rule.');
        }
        $inputVat = $tax > 0 ? $this->ledgers->byCode($businessId, '1403') : null;
        $product = round($total - $tax, 4, PHP_ROUND_HALF_UP);
        $lines = [
            ['accounting_account_id' => $supplier->id, 'amount' => $total, 'type' => 'debit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id],
            ['accounting_account_id' => $purchase->id, 'amount' => $product, 'type' => 'credit'],
        ];
        if ($tax > 0) {
            $lines[] = ['accounting_account_id' => $inputVat->id, 'amount' => $tax, 'type' => 'credit'];
        }

        return $this->journals->post($businessId, 'transaction', $transaction->id, $purpose, $transaction->transaction_date ?: now(), $transaction->created_by, $lines, 'Purchase return '.$transaction->ref_no);
    }

    public function expense(Transaction $transaction)
    {
        if ($transaction->type !== 'expense' || $transaction->status !== 'final') {
            $this->journals->remove($transaction->business_id, 'transaction', $transaction->id, 'expense', $transaction->transaction_date ?: now(), $transaction->created_by, 'Expense is no longer final.');
            return null;
        }

        $businessId = $transaction->business_id;
        $category = $transaction->expense_category_id ? \App\ExpenseCategory::find($transaction->expense_category_id) : null;
        if (! $category) throw new \DomainException('Expense category is missing; an expense or fixed-asset ledger cannot be selected safely.');
        $categoryName = $category->name;
        if ((float) $transaction->final_total <= 0) {
            throw new \DomainException('Expense total must be greater than zero before a journal can be posted.');
        }
        if ((float) $transaction->tax_amount > 0 && empty($transaction->tax_id)) {
            throw new \DomainException('Expense has a tax amount but no selected tax rule.');
        }
        $explicitExpenseTargets = [
            'salary expense' => '6220',
            'office rent' => '6217',
            'electricity bill' => '6219',
            'internet' => '6233',
            'eid bonus' => '6222',
            'incentive' => '6222',
            'office supplies expenses' => '6237',
            'profit share' => '8116',
            'publicity and promotion' => '6111',
            'tax renew' => '6250',
            'company joint stock' => '6250',
            'repair and maintenance expenses' => '6246',
            'product repair' => '6246',
            'product delivery' => '5005',
            'canton fair' => '6242',
            'md / director / cta' => '6254',
            'gmail' => '6236',
            'laptop' => '1504',
        ];
        $categoryKey = mb_strtolower(trim($categoryName));
        $expenseAccount = null;
        if ($categoryKey === 'ta da' || $categoryKey === 'office cost' || $categoryKey === 'administrative expenses') {
            $parent = $this->ledgers->control($businessId, '6210', 'administrative', 'expenses');
            $leafName = $categoryKey === 'ta da' ? 'TA DA Travelling Allowance and Daily Allowance' : 'Administrative Expenses';
            $expenseAccount = $this->ledgers->ensureLeafUnder($businessId, $parent, $leafName);
        } elseif (isset($explicitExpenseTargets[$categoryKey])) {
            $expenseAccount = $this->ledgers->byCode($businessId, $explicitExpenseTargets[$categoryKey]);
        }

        if (! $expenseAccount) {
        if ($transaction->expense_category_id && $transaction->location_id) {
            $location = \App\BusinessLocation::find($transaction->location_id);
            $settings = $location && $location->accounting_default_map ? json_decode($location->accounting_default_map, true) : [];
            $mappedId = $settings['expense_'.$transaction->expense_category_id]['deposit_to'] ?? ($settings['expense']['deposit_to'] ?? null);
            if ($mappedId) {
                $expenseAccount = AccountingAccount::where('business_id', $businessId)->where('id', $mappedId)->where('status', 'active')->where('is_control_ledger', false)->first();
            }
        }
        if (! $expenseAccount) {
            $expenseAccount = AccountingAccount::where('business_id', $businessId)->where('status', 'active')
                ->where('is_control_ledger', false)
                ->whereIn('account_primary_type', ['expenses', 'finance_costs'])
                ->whereRaw('LOWER(name) = ?', [mb_strtolower(trim($categoryName))])->first();
        }
        if (! $expenseAccount) {
            $parent = $this->ledgers->control($businessId, '6200', 'administrative', 'expenses');
            $expenseAccount = $this->ledgers->ensureLeafUnder($businessId, $parent, $categoryName);
        }
        }

        $payable = $this->expensePayable($businessId, $categoryName);
        $amount = round((float) $transaction->final_total, 4, PHP_ROUND_HALF_UP);
        $taxAmount = min(round((float) $transaction->tax_amount, 4, PHP_ROUND_HALF_UP), $amount);
        $lines = [
            ['accounting_account_id' => $expenseAccount->id, 'amount' => $amount - $taxAmount, 'type' => 'debit'],
            ['accounting_account_id' => $payable->id, 'amount' => $amount, 'type' => 'credit'],
        ];
        if ($taxAmount > 0) {
            $inputVat = $this->ledgers->byCode($businessId, '1403');
            $lines[] = ['accounting_account_id' => $inputVat->id, 'amount' => $taxAmount, 'type' => 'debit'];
        }

        return $this->journals->post($businessId, 'transaction', $transaction->id, 'expense', $transaction->transaction_date ?: now(), $transaction->created_by, $lines, 'Expense '.$transaction->ref_no);
    }

    public function payment(TransactionPayment $payment)
    {
        $transaction = $payment->transaction;
        $businessId = $payment->business_id ?: ($transaction ? $transaction->business_id : null);
        if (! $businessId) {
            return null;
        }
        $amount = round((float) $payment->amount, 4, PHP_ROUND_HALF_UP);
        $isReturn = (bool) $payment->is_return;
        if ($amount < 0 || ($amount + (float) $payment->vds_amount + (float) $payment->ait_amount) <= 0) {
            throw new \DomainException('Payment amount is invalid or zero.');
        }

        if (! $transaction) {
            if (! $payment->is_advance || empty($payment->payment_for)) {
                return null;
            }
            $contact = \App\Contact::where('business_id', $businessId)->findOrFail($payment->payment_for);
            $cash = $this->ledgers->cashAccount($businessId, $payment->account_id, $payment->method);
            if ($contact->type === 'supplier') {
                $advanceParent = $this->ledgers->control($businessId, '1400', 'advance', 'asset');
                $advance = $this->ledgers->subledger($businessId, $advanceParent, 'supplier_advance', $contact->id, $this->ledgers->supplierCompanyName($contact));
                $lines = [
                    ['accounting_account_id' => $advance->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit', 'subledger_type' => 'supplier', 'subledger_id' => $contact->id],
                    ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit'],
                ];
            } else {
                $depositParent = $this->ledgers->control($businessId, '2700', 'deferred', 'liability');
                $deposit = $this->ledgers->subledger($businessId, $depositParent, 'customer_advance', $contact->id, $this->ledgers->customerCompanyName($contact));
                $lines = [
                    ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit'],
                    ['accounting_account_id' => $deposit->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit', 'subledger_type' => 'customer', 'subledger_id' => $contact->id],
                ];
            }

            return $this->journals->post($businessId, 'transaction_payment', $payment->id, 'advance', $payment->paid_on ?: now(), $payment->created_by, $lines, $payment->payment_ref_no ?: 'Advance '.$payment->id);
        }

        $salesDeductionOnly = $transaction && $transaction->type === 'sell' && $amount <= 0
            && ((float) $payment->vds_amount + (float) $payment->ait_amount) > 0;
        $cash = ($payment->method === 'advance' || $salesDeductionOnly)
            ? null : $this->ledgers->cashAccount($businessId, $payment->account_id, $payment->method);

        if ($transaction->type === 'sell') {
            $receivable = $this->ledgers->customer($businessId, $transaction->contact_id);
            $vds = round((float) $payment->vds_amount, 4, PHP_ROUND_HALF_UP);
            $ait = round((float) $payment->ait_amount, 4, PHP_ROUND_HALF_UP);
            if ($payment->method === 'advance') {
                $vds = 0;
                $ait = 0;
            }
            $settled = round($amount + $vds + $ait, 4, PHP_ROUND_HALF_UP);
            if ($payment->method === 'advance') {
                $deposit = $this->ledgers->subledger($businessId, $this->ledgers->control($businessId, '2700', 'deferred', 'liability'), 'customer_advance', $transaction->contact_id, $receivable->name);
                $lines = [
                    ['accounting_account_id' => $deposit->id, 'amount' => $settled, 'type' => $isReturn ? 'credit' : 'debit', 'subledger_type' => 'customer', 'subledger_id' => $transaction->contact_id],
                    ['accounting_account_id' => $receivable->id, 'amount' => $settled, 'type' => $isReturn ? 'debit' : 'credit', 'subledger_type' => 'customer_company', 'subledger_id' => $receivable->source_id],
                ];
            } else {
                $lines = [];
                if ($amount > 0) {
                    $lines[] = ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit'];
                }
                $lines[] = ['accounting_account_id' => $receivable->id, 'amount' => $settled, 'type' => $isReturn ? 'debit' : 'credit', 'subledger_type' => 'customer_company', 'subledger_id' => $receivable->source_id];
            }
            if ($vds > 0 && $payment->method !== 'advance') {
                $vdsParent = $this->ledgers->control($businessId, '1400', 'advance', 'asset');
                $vdsLedger = $this->ledgers->ensureLeafUnder($businessId, $vdsParent, 'VDS Receivable');
                $lines[] = ['accounting_account_id' => $vdsLedger->id, 'amount' => $vds, 'type' => $isReturn ? 'credit' : 'debit'];
            }
            if ($ait > 0 && $payment->method !== 'advance') {
                $aitParent = $this->ledgers->control($businessId, '1400', 'advance', 'asset');
                $aitLedger = $this->ledgers->ensureLeafUnder($businessId, $aitParent, 'AIT Receivable');
                $lines[] = ['accounting_account_id' => $aitLedger->id, 'amount' => $ait, 'type' => $isReturn ? 'credit' : 'debit'];
            }
        } elseif ($transaction->type === 'purchase_order') {
            if (! in_array($transaction->status, ['ordered', 'partial'], true)) {
                throw new \DomainException('Supplier advances can only be posted against an open purchase order.');
            }
            if ($payment->method === 'advance') {
                throw new \DomainException('Choose the actual bank or cash account paid for the purchase order.');
            }
            $supplier = $this->ledgers->supplier($businessId, $transaction->contact_id);
            $advance = $this->ledgers->subledger(
                $businessId,
                $this->ledgers->control($businessId, '1400', 'advance', 'asset'),
                'supplier_advance',
                $transaction->contact_id,
                $this->ledgers->supplierCompanyName($transaction->contact)
            );
            $lines = [
                ['accounting_account_id' => $advance->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id],
                ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit'],
            ];
        } elseif ($transaction->type === 'purchase') {
            $supplier = $this->ledgers->supplier($businessId, $transaction->contact_id);
            $isAdvance = (bool) $payment->is_advance;
            $payable = $supplier;
            if ($isAdvance) {
                $payable = $this->ledgers->subledger($businessId, $this->ledgers->control($businessId, '1400', 'advance', 'asset'), 'supplier_advance', $transaction->contact_id, $supplier->name);
            }
            if ($payment->method === 'advance') {
                $advance = $this->ledgers->subledger($businessId, $this->ledgers->control($businessId, '1400', 'advance', 'asset'), 'supplier_advance', $transaction->contact_id, $supplier->name);
                $lines = [
                    ['accounting_account_id' => $supplier->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id],
                    ['accounting_account_id' => $advance->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id],
                ];
            } else {
                $lines = [
                    ['accounting_account_id' => $payable->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id],
                    ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit'],
                ];
            }
        } elseif ($transaction->type === 'sell_return') {
            $receivable = $this->ledgers->customer($businessId, $transaction->contact_id);
            $lines = [
                ['accounting_account_id' => $receivable->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit', 'subledger_type' => 'customer_company', 'subledger_id' => $receivable->source_id],
                ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit'],
            ];
        } elseif ($transaction->type === 'purchase_return') {
            $supplier = $this->ledgers->supplier($businessId, $transaction->contact_id);
            $lines = [
                ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit'],
                ['accounting_account_id' => $supplier->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit', 'subledger_type' => 'supplier', 'subledger_id' => $transaction->contact_id],
            ];
        } elseif ($transaction->type === 'expense') {
            $category = $transaction->expense_category_id ? \App\ExpenseCategory::find($transaction->expense_category_id) : null;
            $payable = $this->expensePayable($businessId, $category ? $category->name : 'General Expenses');
            $lines = [
                ['accounting_account_id' => $payable->id, 'amount' => $amount, 'type' => $isReturn ? 'credit' : 'debit'],
                ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => $isReturn ? 'debit' : 'credit'],
            ];
        } else {
            return null;
        }

        return $this->journals->post($businessId, 'transaction_payment', $payment->id, 'payment', $payment->paid_on ?: now(), $payment->created_by, $lines, $payment->payment_ref_no ?: 'Payment '.$payment->id);
    }

    protected function expensePayable($businessId, $categoryName)
    {
        $category = mb_strtolower(trim((string) $categoryName));
        $code = null;
        $label = null;
        $known = [
            'ta da' => 'TA DA Payable', 'eid bonus' => 'Eid Bonus Payable',
            'incentive' => 'Incentive Payable', 'office supplies expenses' => 'Office Supplies Payable',
            'profit share' => 'Profit Share Payable', 'publicity and promotion' => 'Publicity and Promotion Payable',
            'tax renew' => 'TAX Renew Payable', 'company joint stock' => 'Company Joint Stock Payable',
            'repair and maintenance expenses' => 'Repair & Maintenance Payable', 'product repair' => 'Product Repair Payable',
            'product delivery' => 'Product Delivery Payable', 'canton fair' => 'Canton Fair Payable',
            'md / director / cta' => 'MD Director CTA Payable', 'gmail' => 'Gmail Software Payable',
            'office cost' => 'Office Cost Payable', 'administrative expenses' => 'Administrative Expenses Payable',
            'laptop' => 'Laptop Asset Payable',
        ];
        if (isset($known[$category])) {
            $label = $known[$category];
        } elseif (strpos($category, 'salary') !== false || strpos($category, 'wage') !== false) {
            $code = '2116';
            $label = 'Salary Payable';
        } elseif (strpos($category, 'rent') !== false) {
            $code = '2117';
            $label = 'Office Rent Payable';
        } elseif (strpos($category, 'electric') !== false || strpos($category, 'utility') !== false) {
            $code = '2118';
            $label = 'Utility Payable';
        } elseif (strpos($category, 'internet') !== false || strpos($category, 'telephone') !== false) {
            $code = '2119';
            $label = 'Internet and Telephone Payable';
        }

        if ($code) {
            try {
                return $this->ledgers->byCode($businessId, $code);
            } catch (\DomainException $exception) {
                return $this->ledgers->subledger($businessId, $this->ledgers->control($businessId, '2450', 'expense', 'liability'), 'expense_payable', abs(crc32($label)), $label);
            }
        }

        if ($label === null) {
            $label = 'Expense Payable Clearing';
        }

        return $this->ledgers->subledger($businessId, $this->ledgers->control($businessId, '2450', 'expense', 'liability'), 'expense_payable', abs(crc32($label)), $label);
    }

    public function investment(InvestmentTransaction $entry, $isDeleted = false)
    {
        $investment = $entry->investment ?: \App\Models\Investment::findOrFail($entry->investment_id);
        $businessId = $investment->business_id;
        $purpose = 'investment_flow';
        if ($isDeleted) {
            return $this->journals->remove($businessId, 'investment_transaction', $entry->id, $purpose, $entry->transaction_date ?: now(), $entry->created_by, 'Investment entry deleted.');
        }

        $investor = $this->ledgers->investor($businessId, $investment->investor_id);
        $cash = $this->ledgers->cashAccount($businessId, $entry->account_id, null);
        $amount = round((float) $entry->amount, 4, PHP_ROUND_HALF_UP);
        if ($amount <= 0) throw new \DomainException('Investor transaction amount must be greater than zero.');
        if ($entry->type === InvestmentTransaction::TYPE_RETURN) {
            $funded = (float) InvestmentTransaction::where('investment_id', $investment->id)
                ->whereIn('type', [InvestmentTransaction::TYPE_INVESTMENT, InvestmentTransaction::TYPE_TOP_UP])->sum('amount');
            $priorReturns = (float) InvestmentTransaction::where('investment_id', $investment->id)
                ->where('type', InvestmentTransaction::TYPE_RETURN)->where('id', '!=', $entry->id)->sum('amount');
            $principal = min($amount, max($funded - $priorReturns, 0));
            $profit = round($amount - $principal, 4, PHP_ROUND_HALF_UP);
            $lines = [
                ['accounting_account_id' => $investor->id, 'amount' => $principal, 'type' => 'debit', 'subledger_type' => 'investor', 'subledger_id' => $investment->investor_id],
                ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => 'credit'],
            ];
            if ($profit > 0) {
                $profitAccount = $this->ledgers->byCode($businessId, '8116');
                $lines[] = ['accounting_account_id' => $profitAccount->id, 'amount' => $profit, 'type' => 'debit'];
            }
        } else {
            $lines = [
                ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => 'debit'],
                ['accounting_account_id' => $investor->id, 'amount' => $amount, 'type' => 'credit', 'subledger_type' => 'investor', 'subledger_id' => $investment->investor_id],
            ];
        }

        return $this->journals->post($businessId, 'investment_transaction', $entry->id, $purpose, $entry->transaction_date ?: now(), $entry->created_by, $lines, $entry->note ?: 'Investment '.$investment->invoice_no);
    }

    public function shippingPayment(PurchaseShippingPayment $payment, $isDeleted = false)
    {
        $purpose = 'shipping_payment';
        if ($isDeleted) {
            return $this->journals->remove($payment->business_id, 'purchase_shipping_payment', $payment->id, $purpose, $payment->paid_on ?: now(), $payment->created_by, 'Shipping payment deleted.');
        }

        $carrier = $this->ledgers->carrier($payment->business_id, $payment->shipping_line_id);
        $cash = $this->ledgers->cashAccount($payment->business_id, $payment->account_id, null);
        $amount = round((float) $payment->amount, 4, PHP_ROUND_HALF_UP);
        if ($amount <= 0) throw new \DomainException('Shipping payment amount must be greater than zero.');
        $lines = [
            ['accounting_account_id' => $carrier->id, 'amount' => $amount, 'type' => 'debit', 'subledger_type' => 'shipping_line', 'subledger_id' => $payment->shipping_line_id],
            ['accounting_account_id' => $cash->id, 'amount' => $amount, 'type' => 'credit'],
        ];

        return $this->journals->post($payment->business_id, 'purchase_shipping_payment', $payment->id, $purpose, $payment->paid_on ?: now(), $payment->created_by, $lines, $payment->note ?: 'Shipping payment for purchase '.$payment->transaction_id);
    }
}
