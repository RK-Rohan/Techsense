@extends('layouts.app')
@section('title', 'Create Sales Invoice')

@section('content')
@php $saleCustomLabels = json_decode(session('business.custom_labels'), true)['sell'] ?? []; @endphp
<section class="content-header">
    <h1>Create Sales Invoice <small>from Sales Order {{ $order->invoice_no }}</small></h1>
</section>
<section class="content">
    @include('layouts.partials.error')
    <div class="box box-solid">
        <div class="box-header with-border"><h3 class="box-title">Sales Details</h3></div>
        <div class="box-body">
            <div class="row">
                <div class="col-sm-3"><strong>Customer</strong><br>{{ $order->contact->name ?? '' }}</div>
                <div class="col-sm-3"><strong>Sales Order</strong><br>{{ $order->invoice_no }}</div>
                <div class="col-sm-3"><strong>Business Location</strong><br>{{ $order->location->name ?? '' }}</div>
                <div class="col-sm-3"><strong>Invoice Date</strong><br>{{ @format_datetime('now') }}</div>
            </div>
            @if(!empty($order->contact->contact_address))
                <div class="row" style="margin-top:15px">
                    <div class="col-sm-6"><strong>Customer Address</strong><br>{!! $order->contact->contact_address !!}</div>
                </div>
            @endif
            @if(!empty($saleCustomLabels))
                <div class="row" style="margin-top:15px">
                    @foreach(range(1, 4) as $fieldNumber)
                        @php
                            $fieldLabel = $saleCustomLabels['custom_field_'.$fieldNumber] ?? '';
                            $fieldValue = $order->{'custom_field_'.$fieldNumber};
                        @endphp
                        @if(!empty($fieldLabel) && !empty($fieldValue))
                            <div class="col-sm-3"><strong>{{ $fieldLabel }}</strong><br>{{ $fieldValue }}</div>
                        @endif
                    @endforeach
                </div>
            @endif
            @if(!empty($receipt))
                <div class="row" style="margin-top:15px">
                    <div class="col-sm-3"><strong>Purchase Receipt</strong><br>{{ $receipt->ref_no }}</div>
                    <div class="col-sm-3"><strong>Receipt Status</strong><br>{{ ucfirst($receipt->status) }}</div>
                </div>
            @endif
        </div>
    </div>

    <div class="box box-solid">
        <div class="box-header with-border"><h3 class="box-title">Products and Quantities</h3></div>
        <div class="box-body">
            <div class="table-responsive">
                <table class="table table-bordered table-striped">
                    <thead><tr><th>#</th><th>Product</th><th>Quantity</th><th>Unit Price (Inc. tax)</th><th>Subtotal</th></tr></thead>
                    <tbody>
                    @foreach($lines as $line)
                        @php
                            $quantity = (float) $quantities[$line->id];
                            $lineSubtotal = $quantity * (float) $line->unit_price_inc_tax;
                        @endphp
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td>
                                {{ $line->product->name ?? '' }}
                                @if(($line->product->type ?? null) === 'variable')
                                    {{ $line->variations->name ?? '' }}
                                @endif
                            </td>
                            <td>{{ number_format($quantity, session('business.quantity_precision', 2), session('currency')['decimal_separator'], session('currency')['thousand_separator']) }} {{ $line->product->unit->short_name ?? '' }}</td>
                            <td>@format_currency($line->unit_price_inc_tax)</td>
                            <td>@format_currency($lineSubtotal)</td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr><th colspan="4" class="text-right">Items Total</th><th>@format_currency($itemsTotal)</th></tr></tfoot>
                </table>
            </div>
            <div class="alert alert-info">The final invoice will use the Sales Order customer, prices, tax, discounts, and allocated charges. Review the selected quantities before submitting.</div>
            <form method="post" action="{{ route('sales-order.partial-invoice.store', $order->id) }}">
                @csrf
                <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
                <input type="hidden" name="review_token" value="{{ $reviewToken }}">
                @if(!empty($receiptId))<input type="hidden" name="purchase_receipt_id" value="{{ $receiptId }}">@endif
                @foreach($quantities as $lineId => $quantity)
                    <input type="hidden" name="quantities[{{ $lineId }}]" value="{{ $quantity }}">
                @endforeach
                <a class="btn btn-default" href="{{ route('sales-order.partial-invoice', $order->id) }}@if(!empty($receiptId))?purchase_receipt_id={{ $receiptId }}@endif">Back to quantities</a>
                <button class="btn btn-primary" type="submit">Submit Final Sales Invoice</button>
            </form>
        </div>
    </div>
</section>
@endsection
