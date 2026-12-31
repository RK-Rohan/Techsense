@extends('layouts.app')
@section('title', __('accounting::lang.trial_balance'))
@section('content')
@include('accounting::layouts.nav')
<section class="content">
  <div class="box box-primary">
    <div class="box-header with-border"><h2 class="box-title">@lang('accounting::lang.trial_balance')</h2></div>
    <div class="box-body">
      <form id="tb-filter" class="row" method="get">
        <div class="col-md-3"><label>Date range</label><input id="date_range_filter" class="form-control" readonly value="{{ @format_date($start_date) }} ~ {{ @format_date($end_date) }}"></div>
        <input type="hidden" name="start_date" id="tb-start" value="{{ $start_date }}"><input type="hidden" name="end_date" id="tb-end" value="{{ $end_date }}">
        <div class="col-md-3"><label>Account type</label><select id="tb-type" class="form-control"><option value="">All account types</option>@foreach($roots as $root)<option value="{{ $root->id }}">{{ $root->name }}</option>@endforeach</select></div>
        <div class="col-md-3"><label>Account search</label><input id="tb-search" class="form-control" placeholder="Code or account name"></div>
        <div class="col-md-3" style="padding-top:25px"><label><input id="tb-zero" type="checkbox"> Hide zero balances</label></div>
      </form>
      <div class="row" style="margin-top:14px">
        @foreach([['opening_debit','Opening debit'],['opening_credit','Opening credit'],['period_debit','Period debit'],['period_credit','Period credit'],['closing_debit','Closing debit'],['closing_credit','Closing credit']] as [$key,$label])
          <div class="col-md-2 col-sm-4"><div class="small-box bg-gray"><div class="inner"><p>{{ $label }}</p><h4>@format_currency($summary[$key])</h4></div></div></div>
        @endforeach
      </div>
      <div class="alert {{ $summary['balanced'] ? 'alert-success' : 'alert-danger' }}" role="status">
        <strong>{{ $summary['balanced'] ? 'Balanced' : 'Unbalanced' }}</strong>
        <span class="pull-right">Difference: @format_currency($summary['difference'])</span>
        <div><small>Balance status and summary are business-wide. Account type, search, and zero-balance controls only change the visible hierarchy.</small></div>
      </div>
      <div class="clearfix" style="margin:12px 0">
        <button type="button" class="btn btn-default btn-sm" id="tb-expand">Expand all</button>
        <button type="button" class="btn btn-default btn-sm" id="tb-collapse">Collapse all</button>
        <button type="button" class="btn btn-default btn-sm" id="tb-refresh">Refresh report</button>
        <button type="button" class="btn btn-default btn-sm pull-right" onclick="window.print()">Print</button>
        <a id="tb-export-pdf" class="btn btn-default btn-sm pull-right" style="margin-right:5px" href="{{ request()->fullUrlWithQuery(['export' => 'pdf']) }}">Export PDF</a>
        <a id="tb-export" class="btn btn-success btn-sm pull-right" style="margin-right:5px" href="{{ request()->fullUrlWithQuery(['export' => 'xlsx']) }}">Export Excel</a>
      </div>
      <div class="table-responsive">
        <table class="table table-bordered table-striped table-hover tb-table">
          <thead><tr><th>Account Code</th><th>Account Name</th><th class="text-right">Opening Balance</th><th class="text-right">Debit</th><th class="text-right">Credit</th><th class="text-right">Closing Balance</th></tr></thead>
          <tbody>@foreach($roots as $root) @include('accounting::report.partials.trial_balance_node', ['node' => $root, 'level' => 0]) @endforeach</tbody>
          <tfoot><tr class="active"><th colspan="2">Grand totals (unique ledger postings)</th><th class="text-right">D @format_currency($summary['opening_debit'])<br>C @format_currency($summary['opening_credit'])</th><th class="text-right">@format_currency($summary['period_debit'])</th><th class="text-right">@format_currency($summary['period_credit'])</th><th class="text-right">D @format_currency($summary['closing_debit'])<br>C @format_currency($summary['closing_credit'])</th></tr></tfoot>
        </table>
      </div>
    </div>
  </div>
</section>
@stop
@section('css')
<style>
.tb-table{margin-bottom:0}.tb-table thead th{position:sticky;top:0;background:#fff;z-index:2}.tb-row{transition:background .15s}.tb-row.type-row{background:#edf4fb;font-weight:700}.tb-row.account-row[data-level="1"]{background:#fafafa}.tb-toggle{border:0;background:transparent;padding:2px 7px;color:#337ab7}.tb-toggle:focus,.tb-toggle:hover{outline:2px solid #337ab7}.tb-name{white-space:nowrap}.tb-amount{text-align:right;white-space:nowrap}.tb-transactions td{background:#fcfcfc}.tb-loader{padding:12px;color:#777}@media print{.content-header,.main-sidebar,.main-header,#tb-filter,.btn{display:none!important}.tb-row{display:table-row!important}.tb-transactions[hidden]{display:none!important}.tb-table thead th{position:static}}
</style>
@stop
@section('javascript')
<script>
$(function(){
  dateRangeSettings.startDate=moment('{{ $start_date }}'); dateRangeSettings.endDate=moment('{{ $end_date }}');
  $('#date_range_filter').daterangepicker(dateRangeSettings,function(start,end){$('#tb-start').val(start.format('YYYY-MM-DD'));$('#tb-end').val(end.format('YYYY-MM-DD'));$('#tb-filter').trigger('submit');});
  $('#date_range_filter').on('cancel.daterangepicker',function(){ $(this).val(''); $('#tb-start,#tb-end').val(''); $('#tb-filter').trigger('submit'); });
  function visibleByFilters(){
    var query=($('#tb-search').val()||'').toLowerCase(), type=$('#tb-type').val(), hideZero=$('#tb-zero').prop('checked');
    if(!query&&!hideZero){$('.tb-row:not(.tb-primary)').hide();$('.tb-primary').each(function(){$(this).toggle(!type||String($(this).data('node'))===type);});return;}
    $('.tb-row:not(.tb-primary)').hide();$('.tb-transactions').prop('hidden',true);$('.tb-primary').each(function(){$(this).toggle(!type||String($(this).data('node'))===type);});
    $('.tb-row:not(.tb-primary)').each(function(){var row=$(this), root=row;while(root.length&&!root.hasClass('tb-primary')){var p=String(root.data('parent')||'');root=p?$('.tb-row[data-node="'+p+'"]').first():$();}var typeOk=root.length&&(!type||String(root.data('node'))===type), match=!query||row.text().toLowerCase().indexOf(query)>=0, zero=row.data('zero')==='1';if(typeOk&&match&&(!hideZero||!zero)){row.show();var parentId=String(row.data('parent')||'');while(parentId){var parent=$('.tb-row[data-node="'+parentId+'"]').first();parent.show();parent.find('>.tb-name .tb-toggle').attr('aria-expanded','true').find('i').removeClass('fa-chevron-right').addClass('fa-chevron-down');parentId=String(parent.data('parent')||'');}}});
  }
  $('#tb-search,#tb-zero,#tb-type').on('input change',visibleByFilters);
  $('.tb-toggle').on('click keydown',function(e){
    if(e.type==='keydown'&&e.key!=='Enter'&&e.key!==' ')return; if(e.type==='keydown')e.preventDefault();
    var button=$(this), row=button.closest('tr'), id=String(row.data('node')), open=button.attr('aria-expanded')==='true';
    button.attr('aria-expanded',String(!open)).attr('aria-label',(open?'Expand ':'Collapse ')+row.find('.tb-name strong').text()).find('i').toggleClass('fa-chevron-right',open).toggleClass('fa-chevron-down',!open);
    $('.tb-row[data-parent="'+id+'"]').toggle(!open); $('#tx-'+id).prop('hidden',open);
    if(open){var descendants=[id];while(descendants.length){var parent=descendants.pop();$('.tb-row[data-parent="'+parent+'"]').each(function(){var child=String($(this).data('node'));$(this).hide();$('#tx-'+child).prop('hidden',true);$(this).find('>.tb-name .tb-toggle').attr('aria-expanded','false').find('i').removeClass('fa-chevron-down').addClass('fa-chevron-right');descendants.push(child);});}}
    var url=row.data('transactions-url'); if(!open&&url&&!row.data('transactions-loaded')){row.data('transactions-loaded',true);var tx=$('#tx-'+row.data('account-id'));tx.prop('hidden',false).find('td').html('<div class="tb-loader">Loading transactions…</div>');$.get(url,{start_date:$('#tb-start').val(),end_date:$('#tb-end').val()}).done(function(html){tx.find('td').html(html);}).fail(function(){tx.find('td').html('<div class="alert alert-danger">Could not load transactions.</div>');});}
  });
  $('#tb-expand').on('click',function(){$('.tb-toggle').each(function(){if($(this).attr('aria-expanded')!=='true')$(this).trigger('click');});});
  $('#tb-collapse').on('click',function(){$('.tb-row:not(.tb-primary)').hide();$('.tb-toggle').attr('aria-expanded','false').find('i').removeClass('fa-chevron-down').addClass('fa-chevron-right');$('.tb-transactions').prop('hidden',true);});
  $('#tb-refresh').on('click',function(){window.location.reload();});
  function applyExportScope(link){var u=new URL(link.href,window.location.origin);u.searchParams.set('account_type',$('#tb-type').val());u.searchParams.set('account_search',$('#tb-search').val());u.searchParams.set('hide_zero',$('#tb-zero').prop('checked')?'1':'0');u.searchParams.set('start_date',$('#tb-start').val());u.searchParams.set('end_date',$('#tb-end').val());link.href=u.toString();}
  $('#tb-export,#tb-export-pdf').on('click',function(){applyExportScope(this);});
});
</script>
@stop
