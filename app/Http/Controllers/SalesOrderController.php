<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Account;
use App\Contact;
use App\PurchaseLine;
use App\TaxRate;
use App\Transaction;
use App\TransactionSellLine;
use App\Utils\ProductUtil;
use App\Utils\BusinessUtil;
use App\Utils\SalesOrderFulfillmentUtil;
use App\Utils\TransactionUtil;
use App\Utils\Util;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\Http\Request;
use App\Events\SellCreatedOrModified;

class SalesOrderController extends Controller
{
    protected $transactionUtil;

    protected $businessUtil;

    protected $commonUtil;

    protected $productUtil;

    protected $fulfillmentUtil;

    /**
     * Constructor
     *
     * @param  ProductUtils  $product
     * @return void
     */
    public function __construct(TransactionUtil $transactionUtil, BusinessUtil $businessUtil, Util $commonUtil, ProductUtil $productUtil, SalesOrderFulfillmentUtil $fulfillmentUtil)
    {
        $this->transactionUtil = $transactionUtil;
        $this->businessUtil = $businessUtil;
        $this->commonUtil = $commonUtil;
        $this->productUtil = $productUtil;
        $this->fulfillmentUtil = $fulfillmentUtil;
        $this->sales_order_statuses = [
            'ordered' => [
                'label' => __('lang_v1.ordered'),
                'class' => 'bg-info',
            ],
            'partial' => [
                'label' => __('lang_v1.partial'),
                'class' => 'bg-yellow',
            ],
            'completed' => [
                'label' => __('restaurant.completed'),
                'class' => 'bg-green',
            ],
        ];
    }

    public function convertQuotation($id)
    {
        return $this->convertSource($id);
    }

    public function convertSource($id)
    {
        abort_unless(auth()->user()->can('so.create'), 403);
        $businessId = request()->session()->get('user.business_id');
        $source = Transaction::where('business_id', $businessId)->where('type', 'sell')->findOrFail($id);
        try {
            $order = $this->fulfillmentUtil->convertSourceTransaction($source, auth()->id());
            return redirect()->action([self::class, 'show'], [$order->id])->with('status', [
                'success' => 1,
                'msg' => 'Source transaction converted to Sales Order '.$order->invoice_no.'.',
            ]);
        } catch (\Exception $e) {
            \Log::error('Sales Order conversion failed: '.$e->getMessage());
            return back()->with('status', ['success' => 0, 'msg' => trans('messages.something_went_wrong')]);
        }
    }

    public function show($id)
    {
        abort_unless(auth()->user()->can('so.view_all') || auth()->user()->can('so.view_own') || auth()->user()->can('so.create'), 403);
        $businessId = request()->session()->get('user.business_id');
        $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')
            ->with(['contact', 'location', 'tax', 'sell_lines.product.unit', 'sell_lines.variations'])
            ->findOrFail($id);
        $sourceTransactionId = $order->source_quotation_id ?: $order->source_transaction_id;
        $sourceTransaction = $sourceTransactionId
            ? Transaction::where('business_id', $businessId)->find($sourceTransactionId)
            : null;
        if (!auth()->user()->can('so.view_all') && auth()->user()->can('so.view_own')) {
            abort_unless((int) $order->created_by === (int) auth()->id(), 403);
        }

        $lines = $this->fulfillmentUtil->quantitiesForOrder($order);
        if (request()->filled('purchase_receipt_id')) {
            $receiptId = (int) request()->input('purchase_receipt_id');
            $receiptAllocations = \App\Models\SalesOrderReceiptAllocation::where('business_id', $businessId)
                ->where('sales_order_id', $order->id)->where('purchase_receipt_id', $receiptId)->get()->keyBy('sales_order_line_id');
            $lines = $lines->filter(function ($line) use ($receiptAllocations) {
                if (!isset($receiptAllocations[$line->id])) return false;
                $allocation = $receiptAllocations[$line->id];
                $fulfillment = $line->fulfillment;
                $fulfillment['available'] = min($fulfillment['available'], max(0, (float) $allocation->allocated_quantity - (float) $allocation->invoiced_quantity));
                $line->fulfillment = $fulfillment;
                return $fulfillment['available'] > 0;
            });
        }
        $invoices = Transaction::where('business_id', $businessId)->where('parent_transaction_id', $order->id)
            ->where('type', 'sell')->where('status', 'final')->with(['sell_lines.product', 'payment_lines'])->orderBy('id')->get();
        $purchaseOrders = Transaction::where('business_id', $businessId)->where('type', 'purchase_order')
            ->whereHas('purchase_lines', function ($query) use ($order) {
                $query->whereIn('sales_order_line_id', $order->sell_lines()->select('id'));
            })->with('purchase_lines')->orderBy('id')->get();
        if (! auth()->user()->can('purchase_order.view_all')
            && ! auth()->user()->can('so.view_all')
            && ! auth()->user()->can('so.view_own')) {
            $purchaseOrders = $purchaseOrders->where('created_by', auth()->id())->values();
        }
        $allocations = \App\Models\SalesOrderReceiptAllocation::where('sales_order_id', $order->id)
            ->with(['receiptLine.transaction', 'receiptLine.product'])->orderBy('id')->get();
        $deliveries = DB::table('sales_order_deliveries')->where('sales_order_id', $order->id)->orderBy('delivered_at')->get();
        $lineKeys = $order->sell_lines()->whereNull('parent_sell_line_id')->get(['product_id', 'variation_id']);
        $candidateReceipts = PurchaseLine::whereHas('transaction', function ($query) use ($businessId, $order) {
            $query->where('business_id', $businessId)->where('location_id', $order->location_id)->where('type', 'purchase')->where('status', 'received');
        })->with(['transaction', 'product', 'variations'])->get()->filter(function ($receiptLine) use ($lineKeys) {
            return $lineKeys->contains(function ($line) use ($receiptLine) {
                return (int) $line->product_id === (int) $receiptLine->product_id && (int) $line->variation_id === (int) $receiptLine->variation_id;
            });
        })->filter(function ($receiptLine) {
            $allocated = (float) \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_line_id', $receiptLine->id)->sum('allocated_quantity');
            return (float) $receiptLine->quantity - (float) $receiptLine->quantity_returned - $allocated > 0.00001;
        });

        $remainingOrderValue = max(0, (float) $order->final_total - (float) $invoices->sum('final_total'));
        $invoicePaid = (float) $invoices->sum(function ($invoice) {
            return $invoice->payment_lines->where('is_return', 0)->sum('amount') - $invoice->payment_lines->where('is_return', 1)->sum('amount');
        });
        $invoiceDue = max(0, (float) $invoices->sum('final_total') - $invoicePaid);
        return view('sales_order.show', compact('order', 'sourceTransaction', 'lines', 'invoices', 'allocations', 'deliveries', 'candidateReceipts', 'purchaseOrders', 'remainingOrderValue', 'invoicePaid', 'invoiceDue'));
    }

    public function partialInvoice($id)
    {
        abort_unless(auth()->user()->can('sell.create') || auth()->user()->can('direct_sell.access'), 403);
        $businessId = request()->session()->get('user.business_id');
        $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')
            ->where('receipt_fulfillment_enabled', 1)->with(['sell_lines.product.unit', 'sell_lines.variations', 'tax'])
            ->findOrFail($id);
        $lines = $this->fulfillmentUtil->quantitiesForOrder($order)->filter(function ($line) {
            return $line->fulfillment['available'] > 0;
        });
        $receiptId = null;
        if (request()->filled('purchase_receipt_id')) {
            $receiptId = (int) request()->input('purchase_receipt_id');
            $receiptAllocations = \App\Models\SalesOrderReceiptAllocation::where('business_id', $businessId)
                ->where('sales_order_id', $order->id)->where('purchase_receipt_id', $receiptId)->get()->keyBy('sales_order_line_id');
            $lines = $lines->filter(function ($line) use ($receiptAllocations) {
                if (!isset($receiptAllocations[$line->id])) return false;
                $allocation = $receiptAllocations[$line->id];
                $fulfillment = $line->fulfillment;
                $fulfillment['available'] = min($fulfillment['available'], max(0, (float) $allocation->allocated_quantity - (float) $allocation->invoiced_quantity));
                $line->fulfillment = $fulfillment;
                return $fulfillment['available'] > 0;
            });
            if ($lines->isEmpty()) {
                return redirect()->route('sales-order.show', [$order->id])->with('status', [
                    'success' => 0,
                    'msg' => 'No eligible quantity remains on this receipt. It may already be invoiced.',
                ]);
            }
        }
        if ($lines->isEmpty()) {
            return redirect()->route('sales-order.show', [$order->id])->with('status', [
                'success' => 0,
                'msg' => 'No received and allocated quantity is available to invoice.',
            ]);
        }
        $idempotencyKey = bin2hex(random_bytes(16));
        return view('sales_order.partial_invoice', compact('order', 'lines', 'receiptId', 'idempotencyKey'));
    }

    public function preparePartialInvoice(Request $request, $id)
    {
        abort_unless(auth()->user()->can('sell.create') || auth()->user()->can('direct_sell.access'), 403);
        $request->validate([
            'quantities' => 'required|array',
            'quantities.*' => 'nullable|numeric|min:0',
            'purchase_receipt_id' => 'nullable|integer',
            'idempotency_key' => 'required|string|max:64',
        ]);
        $businessId = $request->session()->get('user.business_id');
        $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')
            ->where('receipt_fulfillment_enabled', 1)->findOrFail($id);
        $quantities = collect($request->input('quantities'))->map(function ($quantity) {
            return (float) ($quantity ?? 0);
        })->filter(function ($quantity) {
            return $quantity > 0;
        });
        if ($quantities->isEmpty()) {
            throw ValidationException::withMessages(['quantities' => 'Enter a quantity for at least one product.']);
        }
        $validLineIds = $order->sell_lines()->whereNull('parent_sell_line_id')
            ->whereIn('id', $quantities->keys())->pluck('id')->map(function ($lineId) {
                return (int) $lineId;
            })->all();
        if (count($validLineIds) !== $quantities->count()) {
            throw ValidationException::withMessages(['quantities' => 'One or more selected products do not belong to this Sales Order.']);
        }

        $token = bin2hex(random_bytes(16));
        $request->session()->put('sales_order_partial_invoice_review.'.$token, [
            'sales_order_id' => (int) $order->id,
            'quantities' => $quantities->all(),
            'purchase_receipt_id' => $request->input('purchase_receipt_id'),
            'idempotency_key' => $request->input('idempotency_key'),
        ]);

        return redirect()->route('sales-order.partial-invoice.review.show', [$order->id, $token]);
    }

    public function reviewPartialInvoice($id, $token)
    {
        abort_unless(auth()->user()->can('sell.create') || auth()->user()->can('direct_sell.access'), 403);
        $businessId = request()->session()->get('user.business_id');
        $review = request()->session()->get('sales_order_partial_invoice_review.'.$token);
        if (empty($review) || (int) $review['sales_order_id'] !== (int) $id) {
            return redirect()->route('sales-order.show', [$id])->with('status', [
                'success' => 0,
                'msg' => 'The sale review expired. Please select the receipt quantities again.',
            ]);
        }
        $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')
            ->with(['contact', 'location', 'tax'])->findOrFail($id);
        $quantities = collect($review['quantities']);
        $lines = TransactionSellLine::where('transaction_id', $order->id)->whereNull('parent_sell_line_id')
            ->whereIn('id', $quantities->keys())->with(['product.unit', 'variations'])->get();
        if ($lines->count() !== $quantities->count()) {
            return redirect()->route('sales-order.show', [$id])->with('status', [
                'success' => 0,
                'msg' => 'The selected sale lines are no longer available. Please select the receipt quantities again.',
            ]);
        }
        $itemsTotal = $lines->sum(function ($line) use ($quantities) {
            return (float) $quantities[$line->id] * (float) $line->unit_price_inc_tax;
        });
        $originalBase = (float) TransactionSellLine::where('transaction_id', $order->id)
            ->whereNull('parent_sell_line_id')->sum(DB::raw('quantity * unit_price_inc_tax'));
        $isFinalInvoice = true;
        foreach ($order->sell_lines()->whereNull('parent_sell_line_id')->get() as $orderedLine) {
            if ((float) $orderedLine->so_quantity_invoiced + (float) ($quantities[$orderedLine->id] ?? 0) < (float) $orderedLine->quantity - 0.00001) {
                $isFinalInvoice = false;
                break;
            }
        }
        $alreadyAllocatedShipping = (float) DB::table('sales_order_financial_allocations')
            ->where('sales_order_id', $order->id)->where('allocation_type', 'shipping')->sum('amount');
        $allocatedShipping = $isFinalInvoice
            ? round(max(0, (float) $order->shipping_charges - $alreadyAllocatedShipping), 4)
            : ($originalBase > 0 ? round((float) $order->shipping_charges * $itemsTotal / $originalBase, 4) : 0);
        $receipt = null;
        if (!empty($review['purchase_receipt_id'])) {
            $receipt = Transaction::where('business_id', $businessId)->where('type', 'purchase')
                ->where('status', 'received')->find($review['purchase_receipt_id']);
        }
        return view('sales_order.partial_invoice_review', [
            'order' => $order,
            'lines' => $lines,
            'quantities' => $quantities,
            'itemsTotal' => $itemsTotal,
            'allocatedShipping' => $allocatedShipping,
            'receipt' => $receipt,
            'receiptId' => $review['purchase_receipt_id'],
            'idempotencyKey' => $review['idempotency_key'],
            'reviewToken' => $token,
            'paymentTypes' => $this->productUtil->payment_types($order->location, true),
            'paymentAccounts' => Account::forDropdown($businessId, true, false, true),
        ]);
    }

    public function storePartialInvoice(Request $request, $id)
    {
        abort_unless(auth()->user()->can('sell.create') || auth()->user()->can('direct_sell.access'), 403);
        $request->validate([
            'quantities' => 'required|array',
            'quantities.*' => 'nullable|numeric|min:0',
            'purchase_receipt_id' => 'nullable|integer',
            'idempotency_key' => 'required|string|max:64',
            'review_token' => 'nullable|string|size:32',
            'sale_date' => 'required|date',
            'ref_no' => 'nullable|string|max:255',
            'contact_to' => 'nullable|string|max:255',
            'mushak_no' => 'nullable|string|max:255',
            'sale_note' => 'nullable|string',
            'shipping_details' => 'nullable|string',
            'shipping_address' => 'nullable|string',
            'shipping_charges' => 'nullable|numeric|min:0',
            'shipping_status' => 'nullable|string|max:32',
            'delivered_to' => 'nullable|string|max:255',
            'delivery_number' => 'nullable|string|max:255',
            'tracking_number' => 'nullable|string|max:255',
            'payment_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'required|string|max:64',
            'payment_account_id' => 'nullable|integer',
            'payment_note' => 'nullable|string',
            'paid_on' => 'nullable|date',
        ]);
        $businessId = $request->session()->get('user.business_id');

        try {
            $invoice = DB::transaction(function () use ($request, $businessId, $id) {
                $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')
                    ->where('receipt_fulfillment_enabled', 1)->lockForUpdate()->findOrFail($id);
                $requestRecord = DB::table('sales_order_fulfillment_requests')->where('business_id', $businessId)
                    ->where('idempotency_key', $request->input('idempotency_key'))->lockForUpdate()->first();
                if ($requestRecord && $requestRecord->invoice_id) {
                    return Transaction::where('business_id', $businessId)->where('parent_transaction_id', $order->id)->findOrFail($requestRecord->invoice_id);
                }
                if (!$requestRecord) {
                    DB::table('sales_order_fulfillment_requests')->insert([
                        'business_id' => $businessId, 'sales_order_id' => $order->id,
                        'idempotency_key' => $request->input('idempotency_key'), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                } elseif ((int) $requestRecord->sales_order_id !== (int) $order->id) {
                    throw ValidationException::withMessages(['idempotency_key' => 'This request key belongs to a different Sales Order.']);
                }
                $quantities = collect($request->input('quantities'))->map(function ($qty) {
                    return (float) ($qty ?? 0);
                })->filter(function ($qty) { return $qty > 0; })->all();
                if (empty($quantities)) {
                    throw ValidationException::withMessages(['quantities' => 'Enter a quantity for at least one product.']);
                }
                $receiptId = $request->input('purchase_receipt_id');
                if ($receiptId) {
                    Transaction::where('business_id', $businessId)->where('type', 'purchase')->where('status', 'received')->findOrFail($receiptId);
                    abort_unless(\App\Models\SalesOrderReceiptAllocation::where('business_id', $businessId)->where('sales_order_id', $order->id)->where('purchase_receipt_id', $receiptId)->exists(), 404);
                }
                $this->fulfillmentUtil->consumeAllocations($order, $quantities, $receiptId);

                $selectedLines = TransactionSellLine::where('transaction_id', $order->id)->whereIn('id', array_keys($quantities))->lockForUpdate()->get();
                $products = [];
                $itemsTotal = 0.0;
                $itemTaxAmount = 0.0;
                $originalBase = (float) TransactionSellLine::where('transaction_id', $order->id)->whereNull('parent_sell_line_id')
                    ->sum(DB::raw('quantity * unit_price_inc_tax'));
                $selectedBase = 0.0;
                foreach ($selectedLines as $line) {
                    $qty = $quantities[$line->id] ?? 0;
                    if ($qty <= 0 || $qty > (float) $line->quantity) {
                        throw ValidationException::withMessages(['quantities' => 'Invalid invoice quantity.']);
                    }
                    $selectedBase += $qty * (float) $line->unit_price_inc_tax;
                    $itemsTotal += $qty * (float) $line->unit_price_inc_tax;
                    $itemTaxAmount += $qty * (float) $line->item_tax;
                    $products[] = [$line, $qty];
                }

                $isFinalInvoice = true;
                foreach ($order->sell_lines()->whereNull('parent_sell_line_id')->get() as $orderedLine) {
                    $toInvoice = (float) ($quantities[$orderedLine->id] ?? 0);
                    if ((float) $orderedLine->so_quantity_invoiced + $toInvoice < (float) $orderedLine->quantity - 0.00001) {
                        $isFinalInvoice = false;
                        break;
                    }
                }

                $fixedAllocation = function ($type, $total) use ($businessId, $order, $selectedBase, $originalBase, $isFinalInvoice) {
                    $alreadyAllocated = (float) DB::table('sales_order_financial_allocations')
                        ->where('sales_order_id', $order->id)->where('allocation_type', $type)->sum('amount');
                    if ($isFinalInvoice) {
                        return round(max(0, (float) $total - $alreadyAllocated), 4);
                    }
                    return $originalBase > 0 ? round((float) $total * $selectedBase / $originalBase, 4) : 0;
                };

                $discountAmount = 0.0;
                if ($order->discount_type === 'percentage') {
                    $discountAmount = round($itemsTotal * (float) $order->discount_amount / 100, 4);
                } elseif ($order->discount_type === 'fixed' && $originalBase > 0) {
                    $discountAmount = $fixedAllocation('discount', $order->discount_amount);
                }
                $vatRate = $order->tax ? (float) $order->tax->amount : 0;
                $vatAmount = round(max(0, $itemsTotal - $discountAmount) * $vatRate / 100, 4);
                $shipping = $request->filled('shipping_charges')
                    ? round((float) $request->input('shipping_charges'), 4)
                    : $fixedAllocation('shipping', $order->shipping_charges);
                $additionalCharges = [];
                foreach (range(1, 4) as $i) {
                    $additionalCharges[$i] = $fixedAllocation('additional_expense_'.$i, $order->{'additional_expense_value_'.$i});
                }
                $packingCharge = $fixedAllocation('packing_charge', $order->packing_charge);
                $alreadyAllocatedRoundOff = (float) DB::table('sales_order_financial_allocations')->where('sales_order_id', $order->id)->where('allocation_type', 'round_off')->sum('amount');
                $roundOff = $isFinalInvoice
                    ? round((float) $order->round_off_amount - $alreadyAllocatedRoundOff, 4)
                    : ($originalBase > 0 ? round((float) $order->round_off_amount * $selectedBase / $originalBase, 4) : 0);
                $extraCharges = array_sum($additionalCharges) + $packingCharge;
                $grandTotal = round($itemsTotal + $vatAmount - $discountAmount + $shipping + $extraCharges + $roundOff, 2);

                $invoice = $order->replicate();
                $invoice->type = 'sell';
                $invoice->status = 'final';
                $invoice->is_quotation = 0;
                $invoice->sub_status = null;
                $invoice->invoice_no = $this->nextSalesOrderInvoiceNumber($businessId, $order->location_id, $request->input('sale_date'));
                $invoice->parent_transaction_id = $order->id;
                $invoice->source_quotation_id = null;
                $invoice->receipt_fulfillment_enabled = false;
                $invoice->transaction_date = \Carbon\Carbon::parse($request->input('sale_date'))->toDateTimeString();
                $invoice->created_by = auth()->id();
                $invoice->ref_no = $request->input('ref_no', $order->ref_no);
                $invoice->custom_field_1 = $request->input('contact_to', $order->custom_field_1);
                $invoice->custom_field_3 = $request->input('mushak_no', $order->custom_field_3);
                $invoice->additional_notes = $request->input('sale_note', $order->additional_notes);
                $invoice->shipping_details = $request->input('shipping_details', $order->shipping_details);
                $invoice->shipping_address = $request->input('shipping_address', $order->shipping_address);
                $invoice->shipping_status = $request->input('shipping_status', $order->shipping_status ?: 'ordered');
                $invoice->delivered_to = $request->input('delivered_to', $order->delivered_to);
                $invoice->delivery_number = $request->input('delivery_number', $order->delivery_number);
                $invoice->tracking_number = $request->input('tracking_number', $order->tracking_number);
                $invoice->total_before_tax = round($itemsTotal, 4);
                $invoice->item_tax_amount = round($itemTaxAmount, 4);
                $invoice->tax_amount = $vatAmount;
                $invoice->discount_amount = $discountAmount;
                $invoice->shipping_charges = $shipping;
                foreach ($additionalCharges as $i => $amount) {
                    $invoice->{'additional_expense_value_'.$i} = $amount;
                }
                $invoice->packing_charge = $packingCharge;
                $invoice->round_off_amount = $roundOff;
                $invoice->final_total = $grandTotal;
                $invoice->payment_status = 'due';
                $invoice->shipping_status = 'ordered';
                $invoice->save();

                foreach (['discount' => $order->discount_type === 'fixed' ? $discountAmount : 0, 'shipping' => $shipping,
                    'packing_charge' => $packingCharge, 'additional_expense_1' => $additionalCharges[1],
                    'additional_expense_2' => $additionalCharges[2], 'additional_expense_3' => $additionalCharges[3],
                    'additional_expense_4' => $additionalCharges[4], 'round_off' => $roundOff] as $allocationType => $amount) {
                    if ($amount != 0) {
                        DB::table('sales_order_financial_allocations')->insert([
                            'business_id' => $businessId, 'sales_order_id' => $order->id, 'invoice_id' => $invoice->id,
                            'allocation_type' => $allocationType, 'amount' => $amount, 'created_at' => now(), 'updated_at' => now(),
                        ]);
                    }
                }

                foreach ($products as [$sourceLine, $qty]) {
                    $newLine = $sourceLine->replicate();
                    $newLine->transaction_id = $invoice->id;
                    $newLine->so_line_id = $sourceLine->id;
                    $newLine->so_quantity_invoiced = 0;
                    $newLine->quantity = $qty;
                    $newLine->secondary_unit_quantity = $sourceLine->quantity > 0
                        ? (float) $sourceLine->secondary_unit_quantity * $qty / (float) $sourceLine->quantity : 0;
                    $newLine->save();
                    $sourceLine->so_quantity_invoiced = (float) $sourceLine->so_quantity_invoiced + $qty;
                    $sourceLine->save();
                }

                $this->fulfillmentUtil->recordInvoiceConsumption($order, $invoice, $receiptId);
                DB::table('sales_order_fulfillment_requests')->where('business_id', $businessId)
                    ->where('idempotency_key', $request->input('idempotency_key'))->update(['invoice_id' => $invoice->id, 'updated_at' => now()]);
                $this->transactionUtil->updateSalesOrderStatus([$order->id]);

                foreach ($invoice->sell_lines as $sellLine) {
                    if ($sellLine->product && $sellLine->product->enable_stock) {
                        $this->productUtil->decreaseProductQuantity($sellLine->product_id, $sellLine->variation_id, $invoice->location_id, $sellLine->quantity);
                    }
                }
                $businessDetails = $this->businessUtil->getDetails($businessId);
                $posSettings = empty($businessDetails->pos_settings) ? $this->businessUtil->defaultPosSettings() : json_decode($businessDetails->pos_settings, true);
                $this->transactionUtil->mapPurchaseSell([
                    'id' => $businessId,
                    'accounting_method' => $request->session()->get('business.accounting_method'),
                    'location_id' => $invoice->location_id,
                    'pos_settings' => $posSettings,
                ], $invoice->sell_lines, 'purchase');
                $paymentAmount = (float) $request->input('payment_amount', 0);
                if ($paymentAmount > 0) {
                    if ($paymentAmount > $invoice->final_total + 0.00001) {
                        throw ValidationException::withMessages(['payment_amount' => 'Payment cannot be greater than the invoice total.']);
                    }
                    $this->transactionUtil->createOrUpdatePaymentLines($invoice, [[
                        'amount' => $paymentAmount,
                        'method' => $request->input('payment_method'),
                        'account_id' => $request->input('payment_account_id'),
                        'paid_on' => $request->input('paid_on'),
                        'note' => $request->input('payment_note'),
                    ]], $businessId, auth()->id());
                }
                app(\App\Utils\ModuleUtil::class)->getModuleData('after_sale_saved', ['transaction' => $invoice, 'input' => []]);

                return $invoice;
            });

            SellCreatedOrModified::dispatch($invoice);

            if ($request->filled('review_token')) {
                $request->session()->forget('sales_order_partial_invoice_review.'.$request->input('review_token'));
            }

            return redirect()->route('sales-order.show', [$id])->with('status', [
                'success' => 1, 'msg' => 'Partial invoice '.$invoice->invoice_no.' created.',
            ]);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error('Partial invoice creation failed: '.$e->getMessage());
            return back()->withInput()->with('status', ['success' => 0, 'msg' => trans('messages.something_went_wrong')]);
        }
    }

    private function nextSalesOrderInvoiceNumber($businessId, $locationId, $invoiceDate)
    {
        $year = \Carbon\Carbon::parse($invoiceDate)->format('Y');
        do {
            $generated = $this->transactionUtil->getInvoiceNumber($businessId, 'final', $locationId);
            $sequence = preg_replace('~^.*[/-]~', '', (string) $generated);
            $invoiceNumber = $year.'/'.$sequence;
        } while (Transaction::where('business_id', $businessId)->where('invoice_no', $invoiceNumber)->exists());

        return $invoiceNumber;
    }

    public function deliveryForm($id, $invoiceId)
    {
        abort_unless(auth()->user()->can('sell.update') || auth()->user()->can('direct_sell.access') || auth()->user()->can('so.update'), 403);
        $businessId = request()->session()->get('user.business_id');
        $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')->findOrFail($id);
        $invoice = Transaction::where('business_id', $businessId)->where('parent_transaction_id', $order->id)
            ->where('type', 'sell')->where('status', 'final')->with('sell_lines.product')->findOrFail($invoiceId);
        $lines = $invoice->sell_lines->map(function ($line) use ($order) {
            $line->delivered_quantity = (float) DB::table('sales_order_deliveries')->where('invoice_line_id', $line->id)->sum('quantity');
            $line->delivery_remaining = max(0, (float) $line->quantity - $line->delivered_quantity);
            return $line;
        });
        return view('sales_order.delivery', compact('order', 'invoice', 'lines'));
    }

    public function storeDelivery(Request $request, $id, $invoiceId)
    {
        abort_unless(auth()->user()->can('sell.update') || auth()->user()->can('direct_sell.access') || auth()->user()->can('so.update'), 403);
        $request->validate(['quantities' => 'required|array', 'quantities.*' => 'nullable|numeric|min:0', 'delivery_number' => 'nullable|string|max:255']);
        $businessId = $request->session()->get('user.business_id');
        try {
            DB::transaction(function () use ($request, $id, $invoiceId, $businessId) {
                $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')->lockForUpdate()->findOrFail($id);
                $invoice = Transaction::where('business_id', $businessId)->where('parent_transaction_id', $order->id)
                    ->where('type', 'sell')->where('status', 'final')->lockForUpdate()->findOrFail($invoiceId);
                $lines = TransactionSellLine::where('transaction_id', $invoice->id)->lockForUpdate()->get()->keyBy('id');
                $entered = false;
                foreach ($request->input('quantities', []) as $lineId => $rawQuantity) {
                    $quantity = (float) ($rawQuantity ?? 0);
                    if ($quantity <= 0) continue;
                    $line = $lines->get((int) $lineId);
                    if (!$line) throw ValidationException::withMessages(['quantities' => 'A delivery line does not belong to this invoice.']);
                    $delivered = (float) DB::table('sales_order_deliveries')->where('invoice_line_id', $line->id)->lockForUpdate()->sum('quantity');
                    if ($delivered + $quantity > (float) $line->quantity + 0.00001) {
                        throw ValidationException::withMessages(['quantities' => 'Delivery quantity exceeds the invoiced quantity.']);
                    }
                    DB::table('sales_order_deliveries')->insert([
                        'business_id' => $businessId, 'sales_order_id' => $order->id, 'invoice_id' => $invoice->id,
                        'invoice_line_id' => $line->id, 'quantity' => $quantity,
                        'delivery_number' => $request->input('delivery_number'), 'delivered_at' => now(),
                        'delivered_by' => auth()->id(), 'created_at' => now(), 'updated_at' => now(),
                    ]);
                    $entered = true;
                }
                if (!$entered) throw ValidationException::withMessages(['quantities' => 'Enter a delivery quantity for at least one item.']);
                $invoiceDelivered = true;
                $invoicePartiallyDelivered = false;
                foreach ($lines as $line) {
                    $delivered = (float) DB::table('sales_order_deliveries')->where('invoice_line_id', $line->id)->sum('quantity');
                    if ($delivered + 0.00001 < (float) $line->quantity) $invoiceDelivered = false;
                    if ($delivered > 0) $invoicePartiallyDelivered = true;
                }
                $invoice->shipping_status = $invoiceDelivered ? 'delivered' : ($invoicePartiallyDelivered ? 'partial' : 'ordered');
                $invoice->save();
                $this->transactionUtil->updateSalesOrderStatus([$order->id]);
            });
            $updatedInvoice = Transaction::where('business_id', $businessId)->findOrFail($invoiceId);
            event(new \App\Events\SellCreatedOrModified($updatedInvoice));
            return redirect()->route('sales-order.show', $id)->with('status', ['success' => 1, 'msg' => 'Delivery quantities recorded.']);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error('Sales Order delivery recording failed: '.$e->getMessage());
            return back()->withInput()->with('status', ['success' => 0, 'msg' => trans('messages.something_went_wrong')]);
        }
    }

    public function allocateReceiptForm($id, $receiptLineId)
    {
        abort_unless(auth()->user()->can('so.update') || auth()->user()->can('so.create'), 403);
        $businessId = request()->session()->get('user.business_id');
        $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')
            ->where('receipt_fulfillment_enabled', 1)->findOrFail($id);
        $receiptLine = PurchaseLine::whereKey($receiptLineId)->with('transaction', 'product', 'variations')->firstOrFail();
        abort_unless($receiptLine->transaction && $receiptLine->transaction->business_id == $businessId &&
            $receiptLine->transaction->location_id == $order->location_id && $receiptLine->transaction->type == 'purchase' &&
            $receiptLine->transaction->status == 'received', 404);
        $lines = $order->sell_lines()->where('product_id', $receiptLine->product_id)->where('variation_id', $receiptLine->variation_id)->get();
        $allocatedReceipt = (float) \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_line_id', $receiptLine->id)->sum('allocated_quantity');
        $receiptAvailable = max(0, (float) $receiptLine->quantity - (float) $receiptLine->quantity_returned - $allocatedReceipt);
        return view('sales_order.allocate_receipt', compact('order', 'receiptLine', 'lines', 'receiptAvailable'));
    }

    public function storeReceiptAllocation(Request $request, $id, $receiptLineId)
    {
        abort_unless(auth()->user()->can('so.update') || auth()->user()->can('so.create'), 403);
        $request->validate(['sales_order_line_id' => 'required|integer', 'quantity' => 'required|numeric|gt:0']);
        $businessId = $request->session()->get('user.business_id');
        try {
            DB::transaction(function () use ($request, $id, $receiptLineId, $businessId) {
                $order = Transaction::where('business_id', $businessId)->where('type', 'sales_order')
                    ->where('receipt_fulfillment_enabled', 1)->lockForUpdate()->findOrFail($id);
                $receiptLine = PurchaseLine::whereKey($receiptLineId)->lockForUpdate()->firstOrFail();
                $receipt = Transaction::where('business_id', $businessId)->where('location_id', $order->location_id)
                    ->where('type', 'purchase')->where('status', 'received')->findOrFail($receiptLine->transaction_id);
                $salesLine = TransactionSellLine::where('transaction_id', $order->id)->lockForUpdate()->findOrFail($request->input('sales_order_line_id'));
                $purchaseOrderLine = $receiptLine->purchase_order_line;
                if ($purchaseOrderLine && !empty($purchaseOrderLine->sales_order_line_id) && (int) $purchaseOrderLine->sales_order_line_id !== (int) $salesLine->id) {
                    throw ValidationException::withMessages(['sales_order_line_id' => 'This purchase order line is explicitly linked to a different Sales Order line.']);
                }
                if ($salesLine->product_id != $receiptLine->product_id || $salesLine->variation_id != $receiptLine->variation_id) {
                    throw ValidationException::withMessages(['sales_order_line_id' => 'The selected product does not match this receipt line.']);
                }
                $allocation = \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_line_id', $receiptLine->id)
                    ->where('sales_order_line_id', $salesLine->id)->lockForUpdate()->first();
                $allocatedReceipt = (float) \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_line_id', $receiptLine->id)->sum('allocated_quantity');
                $allocatedOrder = (float) \App\Models\SalesOrderReceiptAllocation::where('sales_order_line_id', $salesLine->id)->sum('allocated_quantity');
                $receiptAvailable = max(0, (float) $receiptLine->quantity - (float) $receiptLine->quantity_returned - $allocatedReceipt);
                $orderAvailable = max(0, (float) $salesLine->quantity - (float) $salesLine->so_quantity_invoiced - $allocatedOrder);
                $qty = (float) $request->input('quantity');
                if ($qty > $receiptAvailable + 0.00001 || $qty > $orderAvailable + 0.00001) {
                    throw ValidationException::withMessages(['quantity' => 'Allocation exceeds received or remaining Sales Order quantity.']);
                }
                \App\Models\SalesOrderReceiptAllocation::updateOrCreate(
                    ['purchase_receipt_line_id' => $receiptLine->id, 'sales_order_line_id' => $salesLine->id],
                    ['business_id' => $businessId, 'sales_order_id' => $order->id,
                        'purchase_order_line_id' => $receiptLine->purchase_order_line_id,
                        'purchase_receipt_id' => $receipt->id,
                        'allocated_quantity' => (float) ($allocation->allocated_quantity ?? 0) + $qty,
                        'invoiced_quantity' => (float) ($allocation->invoiced_quantity ?? 0), 'created_by' => auth()->id()]
                );
            });
            return redirect()->route('sales-order.show', $id)->with('status', ['success' => 1, 'msg' => 'Receipt quantity allocated to Sales Order.']);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Exception $e) {
            \Log::error('Receipt allocation failed: '.$e->getMessage());
            return back()->withInput()->with('status', ['success' => 0, 'msg' => trans('messages.something_went_wrong')]);
        }
    }

    /**
     * Display a listing of the resource.
     *
     * @return \Illuminate\Http\Response
     */
    public function index()
    {
        if (! auth()->user()->can('so.view_own') && ! auth()->user()->can('so.view_all') && ! auth()->user()->can('so.create')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = request()->session()->get('user.business_id');

        $business_locations = BusinessLocation::forDropdown($business_id, false);
        $customers = Contact::customersDropdown($business_id, false);

        $shipping_statuses = $this->transactionUtil->shipping_statuses();

        $sales_order_statuses = [];
        foreach ($this->sales_order_statuses as $key => $value) {
            $sales_order_statuses[$key] = $value['label'];
        }

        return view('sales_order.index')
            ->with(compact('business_locations', 'customers', 'shipping_statuses', 'sales_order_statuses'));
    }

    public function getSalesOrders($customer_id)
    {
        $business_id = request()->session()->get('user.business_id');
        $location_id = request()->input('location_id');

        $sales_orders = Transaction::where('business_id', $business_id)
                            ->where('location_id', $location_id)
                            ->where('type', 'sales_order')
                            ->whereIn('status', ['partial', 'ordered'])
                            ->where('contact_id', $customer_id)
                            ->select('invoice_no as text', 'id')
                            ->get();

        return $sales_orders;
    }

    /**
     * get required resources
     *
     * to edit sales order status
     *
     * @return \Illuminate\Http\Response
     */
    public function getEditSalesOrderStatus(Request $request, $id)
    {
        $is_admin = $this->businessUtil->is_admin(auth()->user());
        if (! $is_admin) {
            abort(403, 'Unauthorized action.');
        }

        if ($request->ajax()) {
            $business_id = request()->session()->get('user.business_id');
            $transaction = Transaction::where('business_id', $business_id)
                                ->findOrFail($id);

            $status = $transaction->status;
            $statuses = $this->sales_order_statuses;

            return view('sales_order.edit_status_modal')
                ->with(compact('id', 'status', 'statuses'));
        }
    }

    /**
     * updare sales order status
     *
     * @return \Illuminate\Http\Response
     */
    public function postEditSalesOrderStatus(Request $request, $id)
    {
        $is_admin = $this->businessUtil->is_admin(auth()->user());
        if (! $is_admin) {
            abort(403, 'Unauthorized action.');
        }

        if ($request->ajax()) {
            try {
                $business_id = request()->session()->get('user.business_id');
                $transaction = Transaction::where('business_id', $business_id)
                                ->findOrFail($id);

                $transaction_before = $transaction->replicate();

                $transaction->status = $request->input('status');
                $transaction->save();

                $activity_property = ['from' => $transaction_before->status, 'to' => $request->input('status')];
                $this->commonUtil->activityLog($transaction, 'status_updated', $transaction_before, $activity_property);

                $output = [
                    'success' => 1,
                    'msg' => trans('lang_v1.success'),
                ];
            } catch (\Exception $e) {
                \Log::emergency('File:'.$e->getFile().'Line:'.$e->getLine().'Message:'.$e->getMessage());
                $output = [
                    'success' => 0,
                    'msg' => trans('messages.something_went_wrong'),
                ];
            }

            return $output;
        }
    }
}
