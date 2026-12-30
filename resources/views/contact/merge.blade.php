@extends('layouts.app')
@section('title', 'Merge Contacts')

@section('content')
<section class="content-header"><h1>Merge {{ ucfirst($type) }} Contacts</h1></section>
<section class="content">
    @if(session('status'))
        <div class="alert alert-success">{{ session('status') }}</div>
    @endif
    @if($errors->any())
        <div class="alert alert-danger"><ul>@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    @if(session('merge_result'))
        @php($result = session('merge_result'))
        <div class="alert alert-success">
            Merged into {{ $result['target']['contact_code'] }}. Audit {{ $result['audit_id'] }}.
            <a class="btn btn-xs btn-default" href="{{ route('contacts.merge.backup', $result['audit_id']) }}">Download rollback backup</a>
        </div>
        <div class="box box-success"><div class="box-header"><h3 class="box-title">Before / After</h3></div><div class="box-body">
            <p><strong>Due:</strong> @format_currency($result['before']['amounts']['contact_due_total']) → @format_currency($result['after']['amounts']['contact_due_total'])</p>
            <p><strong>Advance:</strong> @format_currency($result['before']['amounts']['advance_total']) → @format_currency($result['after']['amounts']['advance_total'])</p>
            <p><strong>Journal lines:</strong> {{ $result['before']['counts']['journal_lines'] }} → {{ $result['after']['counts']['journal_lines'] }}</p>
            <p><strong>Ledger balance:</strong> @format_currency($result['before']['amounts']['ledger_balance_total']) → @format_currency($result['after']['amounts']['ledger_balance_total'])</p>
        </div></div>
    @endif

    <div class="box box-primary"><div class="box-header"><h3 class="box-title">Choose target and duplicates</h3></div><div class="box-body">
        <form method="POST" action="{{ route('contacts.merge.preview') }}">
            @csrf
            <input type="hidden" name="type" value="{{ $type }}">
            <div class="form-group"><label>Keep this contact</label>
                <select class="form-control select2" name="target_id" required>
                    <option value="">Select target</option>
                    @foreach($contacts as $contact)
                        <option value="{{ $contact->id }}" @selected(old('target_id', $preview['target']['id'] ?? null) == $contact->id)>{{ $contact->contact_id }} · {{ $contact->supplier_business_name ?: $contact->name }} · {{ $contact->address_line_1 }}</option>
                    @endforeach
                </select>
            </div>
            <div class="form-group"><label>Merge these source contacts</label>
                <select class="form-control select2" name="source_ids[]" multiple required>
                    @foreach($contacts as $contact)
                        <option value="{{ $contact->id }}" @selected(in_array((int) $contact->id, array_map('intval', old('source_ids', collect($preview['sources'] ?? [])->pluck('id')->all()))))>{{ $contact->contact_id }} · {{ $contact->supplier_business_name ?: $contact->name }} · {{ $contact->address_line_1 }}</option>
                    @endforeach
                </select>
            </div>
            <button class="btn btn-primary" type="submit">Preview merge</button>
        </form>
    </div></div>

    @if(!empty($preview))
        <div class="box box-info"><div class="box-header"><h3 class="box-title">Merge preview</h3></div><div class="box-body">
            <p><strong>Target:</strong> {{ $preview['target']['contact_code'] }} — {{ $preview['target']['company'] }} — {{ $preview['target']['address'] }}</p>
            <div class="table-responsive"><table class="table table-bordered table-striped"><thead><tr><th>Source</th><th>Person</th><th>Address</th><th>Mobile / Email</th><th>Tax/BIN</th><th>Due</th></tr></thead><tbody>
                @foreach($preview['sources'] as $source)
                    <tr><td>{{ $source['contact_code'] }} · {{ $source['company'] }}</td><td>{{ $source['name'] }}</td><td>{{ $source['address'] }}</td><td>{{ $source['mobile'] }}<br>{{ $source['email'] }}</td><td>{{ $source['tax_number'] }}</td><td>@format_currency($source['balance'])</td></tr>
                @endforeach
            </tbody></table></div>
            <h4>Linked record counts</h4>
            <div class="table-responsive"><table class="table table-condensed"><tbody>
                @foreach($preview['counts'] as $label => $count)<tr><th>{{ ucwords(str_replace('_', ' ', $label)) }}</th><td>{{ $count }}</td></tr>@endforeach
                @foreach($preview['transactions_by_type'] as $typeName => $summary)<tr><th>{{ ucfirst(str_replace('_', ' ', $typeName)) }} amount</th><td>{{ $summary['count'] }} · @format_currency($summary['amount'])</td></tr>@endforeach
            </tbody></table></div>
            <h4>Amounts and ledger balances</h4>
            <div class="table-responsive"><table class="table table-condensed"><tbody>
                @foreach(['quotation_total'=>'Quotation total','sales_invoice_total'=>'Final sales invoices','sales_payments_total'=>'Sales payments settled','returns_total'=>'Returns','contact_due_total'=>'Due','opening_balance_total'=>'Opening balance','opening_balance_paid'=>'Opening balance paid','opening_balance_net'=>'Opening balance remaining','advance_total'=>'Advance','payment_received_total'=>'Cash/bank received','vat_deducted_total'=>'VAT deducted','ait_deducted_total'=>'AIT deducted','journal_debits'=>'Journal debits','journal_credits'=>'Journal credits','ledger_balance_total'=>'Ledger balance'] as $key => $label)
                    <tr><th>{{ $label }}</th><td>@format_currency($preview['amounts'][$key] ?? 0)</td></tr>
                @endforeach
            </tbody></table></div>
            <h4>Tax/BIN values to preserve</h4>
            <pre>{{ json_encode($preview['tax_values'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) }}</pre>
            <h4>Ledgers</h4>
            <div class="table-responsive"><table class="table table-condensed"><thead><tr><th>Code</th><th>Ledger</th><th>Balance</th></tr></thead><tbody>
                @foreach($preview['ledgers'] as $ledger)<tr><td>{{ $ledger['code'] }}</td><td>{{ $ledger['name'] }}</td><td>@format_currency($ledger['balance'])</td></tr>@endforeach
            </tbody></table></div>
            @if(auth()->user()->can('accounting.manage_accounts'))
                <form method="POST" action="{{ route('contacts.merge.execute') }}" onsubmit="return confirm('Merge the selected contacts and move all listed history to the target?')">
                    @csrf
                    <input type="hidden" name="type" value="{{ $type }}">
                    <input type="hidden" name="target_id" value="{{ $preview['target']['id'] }}">
                    <input type="hidden" name="preview_hash" value="{{ $previewHash }}">
                    @foreach($preview['sources'] as $source)<input type="hidden" name="source_ids[]" value="{{ $source['id'] }}">@endforeach
                    <div class="form-group"><label>Type target code {{ $preview['target']['contact_code'] }} to confirm</label><input class="form-control" name="confirm_contact_code" required></div>
                    <button class="btn btn-danger" type="submit">Merge contacts and ledgers</button>
                </form>
            @else
                <div class="alert alert-warning">You need Accounting: Manage Accounts permission to execute the merge.</div>
            @endif
        </div></div>
    @endif
</section>
@endsection
