@extends('layouts.app')

@section('title', 'Shipping Company Master')

@section('content')
<section class="content-header"><h1>Shipping Company Master</h1></section>
<section class="content">
    @if($errors->any())<div class="alert alert-danger">{{ $errors->first() }}</div>@endif
    @if(session('status'))<div class="alert alert-success">{{ session('status.msg') }}</div>@endif
    <div class="box box-primary">
        <div class="box-header"><h3 class="box-title">Add canonical shipping company</h3></div>
        <div class="box-body">
            <form method="POST" action="{{ route('shipping-lines.master.store') }}" class="form-inline">
                @csrf<label for="shipping_company_name">Company name</label>
                <input id="shipping_company_name" class="form-control" name="name" maxlength="191" required>
                <button class="btn btn-primary">Add company</button>
            </form>
        </div>
    </div>
    <div class="box box-info">
        <div class="box-header"><h3 class="box-title">Canonical list, aliases and safe merges</h3></div>
        <div class="box-body table-responsive">
            <table class="table table-bordered table-striped">
                <thead><tr><th>Canonical company</th><th>Known names</th><th>Add alias</th><th>Merge another company into this one</th></tr></thead>
                <tbody>
                @foreach($shippingLines as $line)
                    <tr>
                        <td>{{ $line->name }}</td>
                        <td>{{ $line->aliases->pluck('alias')->implode(', ') }}</td>
                        <td>
                            <form method="POST" action="{{ route('shipping-lines.aliases.store', $line->id) }}" class="form-inline">
                                @csrf<input class="form-control input-sm" name="alias" maxlength="191" required placeholder="Variant spelling">
                                <button class="btn btn-default btn-sm">Add alias</button>
                            </form>
                        </td>
                        <td>
                            <form method="POST" action="{{ route('shipping-lines.merge', $line->id) }}" class="form-inline" onsubmit="return confirm('Move purchases, shipping allocations and ledger history to {{ addslashes($line->name) }}?')">
                                @csrf<select class="form-control input-sm" name="source_id" required>
                                    <option value="">Choose duplicate</option>
                                    @foreach($shippingLines->where('id', '!=', $line->id) as $source)<option value="{{ $source->id }}">{{ $source->name }}</option>@endforeach
                                </select>
                                <button class="btn btn-warning btn-sm">Merge</button>
                            </form>
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    </div>
</section>
@endsection
