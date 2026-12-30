@extends('layouts.app')

@section('title', 'Ledger Maintenance and Bulk Mapping')

@section('content')
@include('accounting::layouts.nav')
<section class="content-header">
    <h1>Ledger Maintenance and Bulk Mapping</h1>
</section>
<section class="content">
    @if(session('status'))<div class="alert {{ session('status.success') ? 'alert-success' : 'alert-danger' }}">{{ session('status.msg') }}</div>@endif
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    <div class="box box-info">
        <div class="box-header with-border"><h3 class="box-title">Automatic Journal Problems</h3></div>
        <div class="box-body">
            @php($openJournalProblems = $journalProblems ?? collect())
            <p><strong>{{ $openJournalProblems->count() }}</strong> documents need accounting review. Missing account, tax classification, payment account, carrier allocation, or amount will be listed here without creating a guessed journal.</p>
            @if($openJournalProblems->isEmpty())
                <div class="alert alert-success">No automatic journal problems are open.</div>
            @else
                <table class="table table-bordered table-striped">
                    <thead><tr><th>Type</th><th>Reference</th><th>Reason</th><th>Attempts</th><th>Last checked</th></tr></thead>
                    <tbody>
                    @foreach($openJournalProblems as $problem)
                        <tr><td>{{ ucfirst(str_replace('_', ' ', $problem->source_kind)) }}</td><td>{{ $problem->source_reference ?: $problem->source_id }}</td><td>{{ $problem->reason }}</td><td>{{ $problem->attempts }}</td><td>{{ $problem->last_seen_at }}</td></tr>
                    @endforeach
                    </tbody>
                </table>
            @endif
        </div>
    </div>
    <div class="box box-info">
        <div class="box-header with-border"><h3 class="box-title">GL Prefix Series Capacity</h3></div>
        <div class="box-body table-responsive">
            <table class="table table-bordered table-striped table-condensed">
                <thead><tr><th>Head</th><th>Control</th><th>Subledger type</th><th>Prefix range</th><th>Used</th><th>Remaining</th><th>Next code</th><th>Status</th></tr></thead>
                <tbody>
                @foreach(($ledgerSeries ?? []) as $series)
                    <tr class="{{ $series['full'] ? 'danger' : ($series['warning'] ? 'warning' : '') }}">
                        <td>{{ ucfirst(str_replace('_', ' ', $series['head'])) }}</td>
                        <td>{{ $series['control_code'] }} — {{ $series['control_name'] }}</td>
                        <td>{{ $series['subledger_type'] }}</td>
                        <td>{{ $series['range_start'] }}–{{ $series['range_end'] }}</td>
                        <td>{{ $series['used'] }}/{{ $series['capacity'] }}</td>
                        <td>{{ $series['remaining'] }}</td>
                        <td>{{ $series['next_code'] ?? 'none' }}</td>
                        <td>@if($series['full']) Full @elseif($series['warning']) Near capacity @else Available @endif</td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
    <div class="box box-primary">
        <div class="box-header with-border"><h3 class="box-title">Scan and Create Missing Ledgers</h3></div>
        <div class="box-body">
            <p>Scan final sales, received purchases, shipping allocations and investor activity. Blank supplier names are listed as problems and are never guessed.</p>
            <form method="POST" action="{{ route('accounting.ledger-maintenance.preview') }}" class="form-inline">
                @csrf
                <label for="ledger_from">From</label>
                <input id="ledger_from" type="date" class="form-control" name="from" value="{{ $from }}" required>
                <label for="ledger_to">To</label>
                <input id="ledger_to" type="date" class="form-control" name="to" value="{{ $to }}" required>
                <button class="btn btn-primary">Preview missing ledgers</button>
            </form>
            @if($ledgerResult)
                <hr>
                <p><strong>{{ count($ledgerResult['missing']) }}</strong> missing ledgers; <strong>{{ count($ledgerResult['problems']) }}</strong> problems.</p>
                @if(!empty($ledgerResult['created']))
                    <div class="alert alert-success">Created {{ count($ledgerResult['created']) }} ledgers.</div>
                @endif
                @if(!empty($ledgerResult['capacity_issues']))
                    <div class="alert alert-danger">{{ $ledgerResult['capacity_issues'][0]['reason'] }}</div>
                @endif
                @if(count($ledgerResult['missing']))
                    <table class="table table-bordered table-striped"><thead><tr><th>Type</th><th>Name</th><th>Source</th><th>Reference</th></tr></thead><tbody>
                    @foreach($ledgerResult['missing'] as $row)
                        <tr><td>{{ ucfirst($row['kind']) }}</td><td>{{ $row['name'] }}</td><td>{{ $row['source_id'] }}</td><td>{{ $row['reference'] }}</td></tr>
                    @endforeach
                    </tbody></table>
                    @if(empty($ledgerResult['capacity_issues']))
                        <form method="POST" action="{{ route('accounting.ledger-maintenance.create') }}" onsubmit="return confirm('Create the previewed missing ledgers?')">
                            @csrf<input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
                            <button class="btn btn-success">Create all missing ledgers</button>
                        </form>
                    @endif
                @endif
                @if(count($ledgerResult['problems']))
                    <h4>Problems</h4><table class="table table-bordered"><thead><tr><th>Reference</th><th>Amount</th><th>Reason</th></tr></thead><tbody>
                    @foreach($ledgerResult['problems'] as $row)<tr><td>{{ $row['reference'] }}</td><td>{{ isset($row['amount']) ? number_format($row['amount'], 2) : '' }}</td><td>{{ $row['reason'] }}</td></tr>@endforeach
                    </tbody></table>
                @endif
            @endif
        </div>
    </div>

    <div class="box box-warning">
        <div class="box-header with-border"><h3 class="box-title">Safe merge of duplicate subledgers</h3></div>
        <div class="box-body">
            <p>Both ledgers must have the same parent. All journal lines and budget values are moved to the target; the source code remains in the chart as inactive. Marico Dhaka and Chattogram merges are blocked.</p>
            <form method="POST" action="{{ route('accounting.ledger-maintenance.merge') }}" class="form-inline" onsubmit="return confirm('Move all source history into the target ledger?')">
                @csrf
                <label>Source duplicate</label><select class="form-control" name="source_id" required><option value="">Choose source</option>@foreach($ledgerAccounts as $account)<option value="{{ $account->id }}">{{ $account->gl_code }} — {{ $account->name }}</option>@endforeach</select>
                <label>Target ledger</label><select class="form-control" name="target_id" required><option value="">Choose target</option>@foreach($ledgerAccounts as $account)<option value="{{ $account->id }}">{{ $account->gl_code }} — {{ $account->name }}</option>@endforeach</select>
                <button class="btn btn-warning">Merge history</button>
            </form>
        </div>
    </div>

    <div class="box box-info">
        <div class="box-header with-border"><h3 class="box-title">Preview and Auto Map Existing Transactions</h3></div>
        <div class="box-body">
            <form method="POST" action="{{ route('accounting.bulk-map.preview') }}" class="form-inline">
                @csrf
                <label for="mapping_type">Type</label>
                <select id="mapping_type" class="form-control" name="type" required>
                    @foreach(['sell' => 'Sales', 'sell_payment' => 'Sales Payments', 'sell_return' => 'Sales Returns', 'purchase' => 'Purchases', 'purchase_payment' => 'Purchase Payments', 'purchase_return' => 'Purchase Returns', 'shipping_payment' => 'Shipping Payments', 'expense' => 'Expenses', 'expense_payment' => 'Expense Payments', 'investment' => 'Investor Transactions'] as $key => $label)
                        <option value="{{ $key }}" @selected(($mappingResult['type'] ?? '') === $key)>{{ $label }}</option>
                    @endforeach
                </select>
                <label for="mapping_from">From</label><input id="mapping_from" type="date" class="form-control" name="from" value="{{ $from }}" required>
                <label for="mapping_to">To</label><input id="mapping_to" type="date" class="form-control" name="to" value="{{ $to }}" required>
                <button class="btn btn-primary">Preview mappings</button>
            </form>
            @if($mappingResult)
                <hr>
                <p>Total: <strong>{{ $mappingResult['total'] }}</strong> · Already mapped: <strong>{{ $mappingResult['mapped'] }}</strong> · Ready: <strong>{{ count($mappingResult['ready']) }}</strong> · Problems: <strong>{{ count($mappingResult['problems']) }}</strong></p>
                @if(!empty($mappingResult['mapped_now']))<div class="alert alert-success">Auto mapped {{ count($mappingResult['mapped_now']) }} transactions.</div>@endif
                @if(count($mappingResult['ready']))
                    <h4>Ready</h4><ul>@foreach($mappingResult['ready'] as $row)<li>{{ $row['reference'] }}</li>@endforeach</ul>
                    <form method="POST" action="{{ route('accounting.bulk-map.run') }}" onsubmit="return confirm('Auto map all ready rows?')">
                        @csrf<input type="hidden" name="type" value="{{ $mappingResult['type'] }}"><input type="hidden" name="from" value="{{ $from }}"><input type="hidden" name="to" value="{{ $to }}">
                        <button class="btn btn-success">Auto Map ready transactions</button>
                    </form>
                @endif
                @if(count($mappingResult['problems']))
                    <h4>Problems</h4><table class="table table-bordered"><thead><tr><th>Reference</th><th>Reason</th></tr></thead><tbody>
                    @foreach($mappingResult['problems'] as $row)<tr><td>{{ $row['reference'] }}</td><td>{{ $row['reason'] }}</td></tr>@endforeach
                    </tbody></table>
                @endif
            @endif
        </div>
    </div>
</section>
@endsection
