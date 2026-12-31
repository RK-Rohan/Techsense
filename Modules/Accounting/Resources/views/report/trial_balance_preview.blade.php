<div class="modal-dialog modal-lg" role="document"><div class="modal-content">
  <div class="modal-header"><button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button><h4 class="modal-title">{{ $payment ? 'Payment / Receipt voucher' : ($header->type === 'journal_entry' ? 'Journal entry' : ($header->type === 'opening_balance' ? 'Opening balance entry' : 'Accounting document')) }} {{ $header->ref_no ?: '' }}</h4></div>
  <div class="modal-body" style="max-height:70vh;overflow:auto">
    <dl class="dl-horizontal"><dt>Date</dt><dd>{{ @format_date($header->operation_date, true) }}</dd>@if(!empty($header->note))<dt>Description</dt><dd>{{ $header->note }}</dd>@endif</dl>
    @if($payment)
      <table class="table table-bordered"><tr><th>Document</th><td>{{ $payment->invoice_no ?: $payment->ref_no }}</td></tr><tr><th>Party</th><td>{{ $payment->contact_name ?: '—' }}</td></tr><tr><th>Payment method</th><td>{{ $payment->method }}</td></tr><tr><th>Amount</th><td>@format_currency($payment->amount)</td></tr><tr><th>Reference</th><td>{{ $payment->payment_ref_no ?: '—' }}</td></tr><tr><th>Note</th><td>{{ $payment->note ?: '—' }}</td></tr></table>
    @else
      <table class="table table-bordered table-striped"><thead><tr><th>Account code</th><th>Account</th><th>Date</th><th class="text-right">Debit</th><th class="text-right">Credit</th><th>Description</th></tr></thead><tbody>
      @foreach($lines as $line)<tr><td>{{ $line->gl_code }}</td><td>{{ $line->name }}</td><td>{{ @format_date($line->operation_date, true) }}</td><td class="text-right">@if($line->type === 'debit') @format_currency($line->amount) @else — @endif</td><td class="text-right">@if($line->type === 'credit') @format_currency($line->amount) @else — @endif</td><td>{{ $line->note ?: '—' }}</td></tr>@endforeach
      </tbody></table>
    @endif
  </div>
  <div class="modal-footer"><button type="button" class="btn btn-default" onclick="window.print()">Print</button><button type="button" class="btn btn-default" data-dismiss="modal">Close</button></div>
</div></div>
