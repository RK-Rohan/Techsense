@extends('layouts.app')
@section('title', 'Create Partial Invoice')

@section('content')
<section class="content-header"><h1>Create Partial Invoice · Sales Order {{ $order->invoice_no }}</h1></section>
<section class="content">
    @include('layouts.partials.error')
    <div class="box box-solid"><div class="box-body">
        <form method="post" action="{{ route('sales-order.partial-invoice.review', $order->id) }}">
            @csrf
            <input type="hidden" name="idempotency_key" value="{{ $idempotencyKey }}">
            @if(!empty($receiptId))<input type="hidden" name="purchase_receipt_id" value="{{ $receiptId }}">@endif
            <p>Only quantities from confirmed purchase receipts allocated to this Sales Order are available.</p>
            <div class="table-responsive"><table class="table table-bordered">
                <thead><tr><th>Invoice</th><th>Product</th><th>Available</th><th>Invoice Now</th><th>Unit Price</th></tr></thead>
                <tbody>
                @foreach($lines as $line)
                    @php $available_quantity = (float) $line->fulfillment['available']; @endphp
                    <tr>
                        <td><input type="checkbox" checked class="invoice-line-toggle"></td>
                        <td>
                            {{ $line->product->name ?? '' }}
                            @if(($line->product->type ?? null) === 'variable')
                                {{ $line->variations->name ?? '' }}
                            @endif
                        </td>
                        <td class="available-qty">{{ number_format($available_quantity, session('business.quantity_precision', 2), session('currency')['decimal_separator'], session('currency')['thousand_separator']) }}</td>
                        <td><input class="form-control input_number invoice-qty" type="number" min="0" max="{{ $line->fulfillment['available'] }}" step="0.0001" name="quantities[{{ $line->id }}]" value="{{ $line->fulfillment['available'] }}"></td>
                        <td>@format_currency($line->unit_price_inc_tax)</td>
                    </tr>
                @endforeach
                </tbody>
            </table></div>
            <div class="alert alert-info">Tax and VAT are copied from the Sales Order and recalculated for selected quantities. Fixed discounts and charges are allocated by the selected order value.</div>
            <a class="btn btn-default" href="{{ route('sales-order.show', $order->id) }}">Cancel</a>
            <button class="btn btn-primary" type="submit">Continue to Sales Form</button>
        </form>
    </div></div>
</section>
@endsection

@section('javascript')
<script>
$(document).on('change', '.invoice-line-toggle', function () {
    var quantityInput = $(this).closest('tr').find('.invoice-qty');
    quantityInput.prop('disabled', !this.checked).val(this.checked ? quantityInput.attr('max') : 0);
});
</script>
@endsection
