<div class="table-responsive">
  <table class="table table-condensed table-bordered">
    <thead><tr><th>Date</th><th>Type</th><th>Reference</th><th>Customer / Supplier</th><th>Description</th><th class="text-right">Debit</th><th class="text-right">Credit</th><th class="text-right">Running balance</th></tr></thead>
    <tbody>
    @forelse($rows as $row)
      @php
        $kind = $row->sub_type ?: ($row->transaction_type ?: 'Accounting entry');
        $label = str_replace('_', ' ', ucfirst($kind));
        if ($row->transaction_type === 'sell') $label = 'Sales invoice';
        elseif ($row->transaction_type === 'purchase') $label = 'Purchase invoice';
        elseif ($row->transaction_type === 'sell_return') $label = 'Sales return';
        elseif ($row->transaction_type === 'purchase_return') $label = 'Purchase return';
      @endphp
      <tr>
        <td>{{ @format_date($row->operation_date, true) }}</td><td>{{ $label }}</td>
        <td>@if($row->document_url)<a href="#" class="btn-modal" data-href="{{ $row->document_url }}" data-container=".view_modal">{{ $row->reference }}</a>@else{{ $row->reference }}@endif</td>
        <td>{{ $row->contact_name ?: '—' }}</td><td>{{ $row->description ?: '—' }}</td>
        <td class="text-right">@if($row->type === 'debit') @format_currency($row->amount) @else — @endif</td><td class="text-right">@if($row->type === 'credit') @format_currency($row->amount) @else — @endif</td>
        <td class="text-right">{{ \Modules\Accounting\Utils\TrialBalanceCalculator::compare($row->running_balance, '0') >= 0 ? 'D ' : 'C ' }}@format_currency(\Modules\Accounting\Utils\TrialBalanceCalculator::compare($row->running_balance, '0') >= 0 ? $row->running_balance : \Modules\Accounting\Utils\TrialBalanceCalculator::subtract('0', $row->running_balance))</td>
      </tr>
    @empty<tr><td colspan="8" class="text-center text-muted">No transactions in this reporting period.</td></tr>@endforelse
    </tbody>
  </table>
  @if($total > $perPage)<div class="text-center"><button type="button" class="btn btn-default btn-xs tb-next" data-page="{{ $page + 1 }}">Load more ({{ $total - ($page * $perPage) }} remaining)</button></div>@endif
</div>
<script>
$('.tb-next').off('click').on('click',function(){var button=$(this),tx=button.closest('.tb-transactions'),accountRow=$('.tb-row[data-account-id="'+tx.data('parent')+'"]'),url=accountRow.data('transactions-url');button.prop('disabled',true).text('Loading…');$.get(url,{start_date:$('#tb-start').val(),end_date:$('#tb-end').val(),page:button.data('page')}).done(function(html){tx.find('td').html(html);});});
</script>
