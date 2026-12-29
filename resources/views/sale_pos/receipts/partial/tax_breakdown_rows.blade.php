<tr>
    <th style="width:50%">Items Total:</th>
    <td class="text-right">{{ $receipt_details->items_subtotal }}</td>
</tr>
@if(!empty($receipt_details->item_tax_amount))
    <tr>
        <th style="width:50%">{!! $receipt_details->item_tax_label !!}</th>
        <td class="text-right">(+) {{ $receipt_details->item_tax_amount }}</td>
    </tr>
@endif
