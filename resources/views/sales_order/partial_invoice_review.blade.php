@extends('layouts.app')
@section('title', 'Create Sales Invoice')

@section('content')
<section class="content-header">
    <h1>Create Sales Invoice <small>from Sales Order {{ $order->invoice_no }}</small></h1>
</section>
<section class="content">
    @include('layouts.partials.error')
    <form method="post" action="{{ route('sales-order.partial-invoice.store', $order->id) }}">
        @csrf
        <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
        <input type="hidden" name="review_token" value="{{ $reviewToken }}">
        @if(!empty($receiptId))<input type="hidden" name="purchase_receipt_id" value="{{ $receiptId }}">@endif

        <div class="box box-solid">
            <div class="box-header with-border"><h3 class="box-title">Sale Details</h3></div>
            <div class="box-body">
                <div class="row">
                    <div class="col-sm-3 form-group"><label>Customer</label><input class="form-control" value="{{ $order->contact->name ?? '' }}" readonly></div>
                    <div class="col-sm-3 form-group"><label>Sales Order</label><input class="form-control" value="{{ $order->invoice_no }}" readonly></div>
                    <div class="col-sm-3 form-group"><label>Business Location</label><input class="form-control" value="{{ $order->location->name ?? '' }}" readonly></div>
                    <div class="col-sm-3 form-group"><label>Sale Date:*</label><input class="form-control" type="datetime-local" name="sale_date" value="{{ old('sale_date', now()->format('Y-m-d\TH:i')) }}" required></div>
                </div>
                <div class="row">
                    <div class="col-sm-6 form-group"><label>Customer Address</label><textarea class="form-control" rows="3" readonly>{{ strip_tags($order->contact->contact_address ?? '') }}</textarea></div>
                    <div class="col-sm-3 form-group"><label>Purchase Receipt</label><input class="form-control" value="{{ $receipt->ref_no ?? 'All available receipts' }}" readonly></div>
                    <div class="col-sm-3 form-group"><label>Receipt Status</label><input class="form-control" value="{{ ucfirst($receipt->status ?? 'received') }}" readonly></div>
                </div>
                <div class="row">
                    <div class="col-sm-4 form-group"><label>PO/Ref No.</label><input class="form-control" name="ref_no" value="{{ old('ref_no', $order->ref_no) }}"></div>
                    <div class="col-sm-4 form-group"><label>Contact To</label><input class="form-control" name="contact_to" value="{{ old('contact_to', $order->custom_field_1) }}"></div>
                    <div class="col-sm-4 form-group"><label>Mushak No.</label><input class="form-control" name="mushak_no" value="{{ old('mushak_no', $order->custom_field_3) }}"></div>
                </div>
            </div>
        </div>

        <div class="box box-solid">
            <div class="box-header with-border"><h3 class="box-title">Products and Quantities</h3></div>
            <div class="box-body table-responsive">
                <table class="table table-bordered table-striped">
                    <thead><tr><th>#</th><th>Product</th><th style="width:180px">Quantity</th><th>Unit Price (Inc. tax)</th><th>Subtotal</th></tr></thead>
                    <tbody>
                    @foreach($lines as $line)
                        @php $quantity = (float) old('quantities.'.$line->id, $quantities[$line->id]); @endphp
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td>{{ $line->product->name ?? '' }} @if(($line->product->type ?? null) === 'variable') {{ $line->variations->name ?? '' }} @endif</td>
                            <td><input class="form-control input_number" type="number" min="0" step="0.01" name="quantities[{{ $line->id }}]" value="{{ $quantity }}"></td>
                            <td>@format_currency($line->unit_price_inc_tax)</td>
                            <td>@format_currency($quantity * (float) $line->unit_price_inc_tax)</td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr><th colspan="4" class="text-right">Selected Items Total</th><th>@format_currency($itemsTotal)</th></tr></tfoot>
                </table>
                <p class="text-muted">Discount and tax settings are copied from the Sales Order. Receipt availability is checked again when you save.</p>
            </div>
        </div>

        <div class="box box-solid">
            <div class="box-header with-border"><h3 class="box-title">Notes and Shipping</h3></div>
            <div class="box-body">
                <div class="row">
                    <div class="col-sm-6 form-group"><label>Sale Note</label><textarea class="form-control" name="sale_note" rows="3">{{ old('sale_note', $order->additional_notes) }}</textarea></div>
                    <div class="col-sm-6 form-group"><label>Shipping Details</label><textarea class="form-control" name="shipping_details" rows="3">{{ old('shipping_details', $order->shipping_details) }}</textarea></div>
                    <div class="col-sm-6 form-group"><label>Shipping Address</label><textarea class="form-control" name="shipping_address" rows="3">{{ old('shipping_address', $order->shipping_address ?: ($order->contact->shipping_address ?? '')) }}</textarea></div>
                    <div class="col-sm-3 form-group"><label>Shipping Charges</label><input class="form-control input_number" type="number" min="0" step="0.01" name="shipping_charges" value="{{ old('shipping_charges', $allocatedShipping) }}"></div>
                    <div class="col-sm-3 form-group"><label>Shipping Status</label><select class="form-control" name="shipping_status"><option value="none" @selected(old('shipping_status', $order->shipping_status ?: 'ordered') === 'none')>None</option><option value="ordered" @selected(old('shipping_status', $order->shipping_status ?: 'ordered') === 'ordered')>Ordered</option><option value="packed" @selected(old('shipping_status', $order->shipping_status) === 'packed')>Packed</option><option value="partial" @selected(old('shipping_status', $order->shipping_status) === 'partial')>Partial</option><option value="shipped" @selected(old('shipping_status', $order->shipping_status) === 'shipped')>Shipped</option><option value="delivered" @selected(old('shipping_status', $order->shipping_status) === 'delivered')>Delivered</option><option value="cancelled" @selected(old('shipping_status', $order->shipping_status) === 'cancelled')>Cancelled</option></select></div>
                    <div class="col-sm-4 form-group"><label>Delivered To</label><input class="form-control" name="delivered_to" value="{{ old('delivered_to', $order->delivered_to) }}"></div>
                    <div class="col-sm-4 form-group"><label>Delivery Number</label><input class="form-control" name="delivery_number" value="{{ old('delivery_number', $order->delivery_number) }}"></div>
                    <div class="col-sm-4 form-group"><label>Tracking Number</label><input class="form-control" name="tracking_number" value="{{ old('tracking_number', $order->tracking_number) }}"></div>
                </div>
            </div>
        </div>

        <div class="box box-solid">
            <div class="box-header with-border"><h3 class="box-title">Add Payment</h3></div>
            <div class="box-body">
                <div class="row">
                    <div class="col-sm-3 form-group"><label>Amount</label><input class="form-control input_number" type="number" min="0" step="0.01" name="payment_amount" value="{{ old('payment_amount', '0.00') }}"></div>
                    <div class="col-sm-3 form-group"><label>Paid On</label><input class="form-control" type="datetime-local" name="paid_on" value="{{ old('paid_on', now()->format('Y-m-d\TH:i')) }}"></div>
                    <div class="col-sm-3 form-group"><label>Payment Method:*</label><select class="form-control" name="payment_method" required>
                        @foreach($paymentTypes as $method => $label)
                            <option value="{{ $method }}" @selected(old('payment_method', array_key_first($paymentTypes)) == $method)>{{ $label }}</option>
                        @endforeach
                    </select></div>
                    <div class="col-sm-3 form-group"><label>Payment Account</label><select class="form-control" name="payment_account_id"><option value="">None</option>@foreach($paymentAccounts as $accountId => $accountName)<option value="{{ $accountId }}" @selected(old('payment_account_id') == $accountId)>{{ $accountName }}</option>@endforeach</select></div>
                    <div class="col-sm-6 form-group"><label>Payment Note</label><input class="form-control" name="payment_note" value="{{ old('payment_note') }}"></div>
                </div>
            </div>
        </div>

        <a class="btn btn-default" href="{{ route('sales-order.partial-invoice', $order->id) }}@if(!empty($receiptId))?purchase_receipt_id={{ $receiptId }}@endif">Back to quantities</a>
        <button class="btn btn-primary" type="submit">Save Final Sales Invoice</button>
    </form>
</section>
@endsection
