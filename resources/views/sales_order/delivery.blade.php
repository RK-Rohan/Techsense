@extends('layouts.app')
@section('title', 'Record Delivery')

@section('content')
<section class="content-header"><h1>Record Delivery · Invoice {{ $invoice->invoice_no }}</h1></section>
<section class="content">
    @include('layouts.partials.error')
    <div class="box box-solid"><div class="box-body">
        <form method="post" action="{{ route('sales-order.delivery.store', [$order->id, $invoice->id]) }}">
            @csrf
            <div class="form-group"><label for="delivery_number">Contact Number</label><input id="delivery_number" name="delivery_number" class="form-control" maxlength="255"></div>
            <div class="table-responsive"><table class="table table-bordered">
                <thead><tr><th>Product</th><th>Invoiced</th><th>Previously Delivered</th><th>Remaining</th><th>Deliver Now</th></tr></thead>
                <tbody>
                @foreach($lines as $line)
                    <tr>
                        <td>{{ $line->product->name ?? '' }}</td>
                        <td>{{ @format_quantity($line->quantity) }}</td>
                        <td>{{ @format_quantity($line->delivered_quantity) }}</td>
                        <td>{{ @format_quantity($line->delivery_remaining) }}</td>
                        <td><input class="form-control input_number" type="number" min="0" max="{{ $line->delivery_remaining }}" step="0.0001" name="quantities[{{ $line->id }}]" value="0"></td></tr>
                @endforeach
                </tbody>
            </table></div>
            <a class="btn btn-default" href="{{ route('sales-order.show', $order->id) }}">Cancel</a>
            <button class="btn btn-primary" type="submit">Save Delivery</button>
        </form>
    </div></div>
</section>
@endsection
