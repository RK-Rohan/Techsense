@extends('layouts.app')
@section('title', __('lang_v1.sales_order'))

@section('content')
<section class="content-header">
    <h1>Sales Order {{ $order->invoice_no }}</h1>
</section>
<section class="content">
    <div class="box box-solid">
        <div class="box-header with-border">
            <h3 class="box-title">{{ $order->contact->name ?? '' }} · {{ @format_date($order->transaction_date) }}</h3>
            <div class="box-tools pull-right">
                @if($purchaseOrders->isNotEmpty())
                    @php $primaryPurchaseOrder = $purchaseOrders->first(); @endphp
                    <a class="btn btn-default btn-modal" href="#" data-href="{{ action([\App\Http\Controllers\PurchaseOrderController::class, 'show'], [$primaryPurchaseOrder->id]) }}" data-container=".view_modal"><i class="fa fa-eye"></i> Show Purchase Order</a>
                @else
                    @if(auth()->user()->can('purchase_order.create') || auth()->user()->can('so.create'))
                        <a class="btn btn-default" href="{{ action([\App\Http\Controllers\PurchaseOrderController::class, 'create']) }}?sales_order_id={{ $order->id }}"><i class="fa fa-plus"></i> Create Purchase Order</a>
                    @endif
                @endif
            </div>
        </div>
        <div class="box-body">
            <div class="row">
                <div class="col-sm-3"><strong>Remaining Order Value</strong><br>@format_currency($remainingOrderValue)</div>
                <div class="col-sm-3"><strong>Invoiced</strong><br>@format_currency($invoices->sum('final_total'))</div>
                <div class="col-sm-3"><strong>Paid</strong><br>@format_currency($invoicePaid)</div>
                <div class="col-sm-3"><strong>Invoice Due</strong><br>@format_currency($invoiceDue)</div>
            </div>
            @php
                $orderedUnits = (float) $lines->sum('quantity');
                $invoicedUnits = (float) $lines->sum('fulfillment.invoiced');
            @endphp
            <div class="progress" style="margin-top:15px"><div class="progress-bar" role="progressbar" style="width: {{ $orderedUnits > 0 ? min(100, $invoicedUnits / $orderedUnits * 100) : 0 }}%">{{ $orderedUnits > 0 ? round($invoicedUnits / $orderedUnits * 100) : 0 }}% invoiced</div></div>
            @if(!empty($order->source_transaction_id) || !empty($order->source_quotation_id))
                <p><strong>Source {{ !empty($order->source_quotation_id) ? 'Quotation' : 'Sale/Draft' }}:</strong> {{ $sourceTransaction->invoice_no ?? ('#'.($order->source_transaction_id ?: $order->source_quotation_id)) }}</p>
            @endif
            @if($purchaseOrders->isNotEmpty())
                <h4 id="purchase-orders">Purchase Orders</h4>
                <ul>
                    @foreach($purchaseOrders as $purchaseOrder)
                        <li><a href="#" data-href="{{ action([\App\Http\Controllers\PurchaseOrderController::class, 'show'], [$purchaseOrder->id]) }}" class="btn-modal" data-container=".view_modal">{{ $purchaseOrder->ref_no }}</a> — {{ ucfirst($purchaseOrder->status) }}</li>
                    @endforeach
                </ul>
            @endif
            <div class="table-responsive">
                <table class="table table-bordered table-striped">
                    <thead><tr>
                        <th>SKU</th><th>Product</th><th>Ordered</th><th>Purchased</th><th>Received / Allocated</th><th>Reserved</th>
                        <th>Available to Invoice</th><th>Invoiced</th><th>Delivered</th><th>Pending Receipt</th><th>Pending Invoice</th><th>Pending Delivery</th>
                    </tr></thead>
                    <tbody>
                    @foreach($lines as $line)
                        @php
                            $orderProductName = trim(preg_replace('/\bDUMMY\b/i', '', $line->product->name ?? ''));
                            $orderVariationName = trim(preg_replace('/\bDUMMY\b/i', '', $line->variations->name ?? ''));
                            $orderProductLabel = trim($orderProductName.' '.$orderVariationName);
                        @endphp
                        <tr>
                            <td>{{ $line->variations->sub_sku ?? ($line->product->sku ?? '--') }}</td>
                            <td>{{ $orderProductLabel }}</td>
                            <td>{{ @format_quantity($line->quantity) }}</td>
                            <td>{{ @format_quantity($line->fulfillment['purchased']) }}</td>
                            <td>{{ @format_quantity($line->fulfillment['received']) }}</td>
                            <td>{{ @format_quantity($line->fulfillment['reserved']) }}</td>
                            <td><strong>{{ @format_quantity($line->fulfillment['available']) }}</strong></td>
                            <td>{{ @format_quantity($line->fulfillment['invoiced']) }}</td>
                            <td>{{ @format_quantity($line->fulfillment['delivered']) }}</td>
                            <td>{{ @format_quantity($line->fulfillment['pending_receipt']) }}</td>
                            <td>{{ @format_quantity($line->fulfillment['pending_invoice']) }}</td>
                            <td>{{ @format_quantity($line->fulfillment['pending_delivery']) }}</td>
                        </tr>
                    @endforeach
                    </tbody>
                </table>
            </div>
            <hr>
            <h4>Purchase Receipt Allocations</h4>
            <div class="table-responsive">
                <table class="table table-condensed">
                    <thead><tr><th>Receipt</th><th>Product</th><th>Allocated</th><th>Invoiced</th><th>Available</th><th></th></tr></thead>
                    <tbody>
                    @forelse($allocations as $allocation)
                        <tr>
                            <td>{{ $allocation->receiptLine->transaction->ref_no ?? ('#'.$allocation->purchase_receipt_id) }}</td>
                            <td>{{ $allocation->receiptLine->product->name ?? '' }}</td>
                            <td>{{ @format_quantity($allocation->allocated_quantity) }}</td>
                            <td>{{ @format_quantity($allocation->invoiced_quantity) }}</td>
                            <td>{{ @format_quantity(max(0, $allocation->allocated_quantity - $allocation->invoiced_quantity)) }}</td>
                            <td>
                                @if((float) $allocation->allocated_quantity - (float) $allocation->invoiced_quantity > 0.00001)
                                    <a class="btn btn-xs btn-primary" href="{{ route('sales-order.partial-invoice', $order->id) }}?purchase_receipt_id={{ $allocation->purchase_receipt_id }}">Create Invoice</a>
                                @else
                                    <span class="text-muted">Invoiced</span>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-muted">No linked receipt allocations yet. Create a Purchase Order from this Sales Order to enable automatic allocation.</td></tr>
                    @endforelse
            @foreach($candidateReceipts as $candidate)
                @php
                    $allocatedCandidate = \App\Models\SalesOrderReceiptAllocation::where('purchase_receipt_line_id', $candidate->id)->sum('allocated_quantity');
                    $candidateRemaining = max(0, (float) $candidate->quantity - (float) $candidate->quantity_returned - (float) $allocatedCandidate);
                @endphp
                <tr>
                    <td>{{ $candidate->transaction->ref_no ?? ('#'.$candidate->transaction_id) }} <span class="label label-default">Unallocated receipt</span></td>
                    <td>{{ $candidate->product->name ?? '' }}</td><td>--</td><td>--</td><td>{{ @format_quantity($candidateRemaining) }}</td>
                    <td><a class="btn btn-xs btn-default" href="{{ route('sales-order.receipt-allocation.create', [$order->id, $candidate->id]) }}">Allocate to this order</a></td>
                </tr>
            @endforeach
                    </tbody>
                </table>
            </div>
            <hr>
            <h4>Invoice History</h4>
            <div class="table-responsive">
                <table class="table table-condensed">
                    <thead><tr><th>Invoice</th><th>Date</th><th>Amount</th><th>Payment</th><th>Delivery</th><th></th></tr></thead>
                    <tbody>
                    @forelse($invoices as $invoice)
                        <tr>
                            <td>{{ $invoice->invoice_no }}</td><td>{{ @format_datetime($invoice->transaction_date) }}</td>
                            <td>@format_currency($invoice->final_total)</td><td>{{ ucfirst($invoice->payment_status ?? 'due') }}</td>
                            <td>{{ ucfirst($invoice->shipping_status ?? 'pending') }}</td>
                            <td>
                                <a href="{{ action([\App\Http\Controllers\SellController::class, 'show'], [$invoice->id]) }}" class="btn-modal" data-container=".view_modal">View</a>
                                @if(auth()->user()->can('sell.update') || auth()->user()->can('direct_sell.access') || auth()->user()->can('so.update'))
                                    · <a href="{{ route('sales-order.delivery.create', [$order->id, $invoice->id]) }}">Record Delivery</a>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="text-muted">No invoices created.</td></tr>
                    @endforelse
                    </tbody>
                </table>
            </div>
            <hr>
            <h4>Delivery History</h4>
            <div class="table-responsive"><table class="table table-condensed">
                <thead><tr><th>Date</th><th>Invoice</th><th>Contact Number</th><th>Quantity</th><th>User</th></tr></thead>
                <tbody>
                @forelse($deliveries as $delivery)
                    <tr><td>{{ @format_datetime($delivery->delivered_at) }}</td><td>{{ $invoices->firstWhere('id', $delivery->invoice_id)->invoice_no ?? ('#'.$delivery->invoice_id) }}</td><td>{{ $delivery->delivery_number ?? '--' }}</td><td>{{ @format_quantity($delivery->quantity) }}</td><td>#{{ $delivery->delivered_by ?? '' }}</td></tr>
                @empty
                    <tr><td colspan="5" class="text-muted">No deliveries recorded.</td></tr>
                @endforelse
                </tbody>
            </table></div>
            <p><strong>Invoiced:</strong> {{ $lines->sum('fulfillment.invoiced') }} / {{ $lines->sum('quantity') }} units</p>
        </div>
    </div>
</section>
@endsection
