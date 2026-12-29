@extends('layouts.app')
@section('title', 'Allocate Purchase Receipt')

@section('content')
<section class="content-header"><h1>Allocate Receipt to Sales Order {{ $order->invoice_no }}</h1></section>
<section class="content">
    @include('layouts.partials.error')
    <div class="box box-solid"><div class="box-body">
        <p><strong>Receipt:</strong> {{ $receiptLine->transaction->ref_no }} · <strong>Product:</strong> {{ $receiptLine->product->name }}</p>
        <p><strong>Unallocated received quantity:</strong> @format_quantity($receiptAvailable)</p>
        <form method="post" action="{{ route('sales-order.receipt-allocation.store', [$order->id, $receiptLine->id]) }}">
            @csrf
            <div class="form-group"><label>Sales Order Line</label><select class="form-control" name="sales_order_line_id" required>
                @foreach($lines as $line)
                    @php($remaining = max(0, (float) $line->quantity - (float) $line->so_quantity_invoiced - (float) \App\Models\SalesOrderReceiptAllocation::where('sales_order_line_id', $line->id)->sum('allocated_quantity')))
                    @if($remaining > 0)
                        <option value="{{ $line->id }}">{{ $line->product->name ?? '' }} {{ $line->variations->name ?? '' }} · remaining {{ @format_quantity($remaining) }}</option>
                    @endif
                @endforeach
            </select></div>
            <div class="form-group"><label>Quantity to Allocate</label><input class="form-control" type="number" min="0.0001" max="{{ $receiptAvailable }}" step="0.0001" name="quantity" value="{{ $receiptAvailable }}" required></div>
            <a class="btn btn-default" href="{{ route('sales-order.show', $order->id) }}">Cancel</a>
            <button class="btn btn-primary" type="submit">Save Allocation</button>
        </form>
    </div></div>
</section>
@endsection
