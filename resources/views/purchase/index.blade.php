@extends('layouts.app')
@section('title', __('purchase.purchases'))

@section('content')

<!-- Content Header (Page header) -->
<section class="content-header no-print">
    <h1>@lang('purchase.purchases')
        <small></small>
    </h1>
    <!-- <ol class="breadcrumb">
        <li><a href="#"><i class="fa fa-dashboard"></i> Level</a></li>
        <li class="active">Here</li>
    </ol> -->
</section>

<!-- Main content -->
<section class="content no-print">
    @component('components.filters', ['title' => __('report.filters'), 'class' => 'purchase-list-filters'])
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('purchase_list_filter_location_id',  __('purchase.business_location') . ':') !!}
                {!! Form::select('purchase_list_filter_location_id', $business_locations, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'placeholder' => __('lang_v1.all')]); !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('purchase_list_filter_supplier_id',  __('purchase.supplier') . ':') !!}
                {!! Form::select('purchase_list_filter_supplier_id[]', $suppliers, null, ['class' => 'form-control select2', 'multiple' => 'multiple', 'id' => 'purchase_list_filter_supplier_id', 'style' => 'width:100%', 'data-placeholder' => __('lang_v1.all')]); !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('purchase_list_filter_status',  __('purchase.purchase_status') . ':') !!}
                {!! Form::select('purchase_list_filter_status[]', $orderStatuses, null, ['class' => 'form-control select2', 'multiple' => 'multiple', 'id' => 'purchase_list_filter_status', 'style' => 'width:100%', 'data-placeholder' => __('lang_v1.all')]); !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('purchase_list_filter_payment_status',  __('purchase.payment_status') . ':') !!}
                {!! Form::select('purchase_list_filter_payment_status[]', ['paid' => __('lang_v1.paid'), 'due' => __('lang_v1.due'), 'partial' => __('lang_v1.partial'), 'overdue' => __('lang_v1.overdue')], null, ['class' => 'form-control select2', 'multiple' => 'multiple', 'id' => 'purchase_list_filter_payment_status', 'style' => 'width:100%', 'data-placeholder' => __('lang_v1.all')]); !!}
            </div>
        </div>
        <div class="col-md-3">
            <div class="form-group">
                {!! Form::label('purchase_list_filter_date_range', __('report.date_range') . ':') !!}
                {!! Form::text('purchase_list_filter_date_range', null, ['placeholder' => __('lang_v1.select_a_date_range'), 'class' => 'form-control', 'readonly']); !!}
            </div>
        </div>
    @endcomponent

    @component('components.widget', ['class' => 'box-primary', 'title' => __('purchase.all_purchases')])
        @can('purchase.create')
            @slot('tool')
                <div class="box-tools">
                    <a class="btn btn-block btn-primary" href="{{action([\App\Http\Controllers\PurchaseController::class, 'create'])}}">
                    <i class="fa fa-plus"></i> @lang('messages.add')</a>
                </div>
            @endslot
        @endcan
        @include('purchase.partials.purchase_table')
    @endcomponent

    <div class="modal fade product_modal" tabindex="-1" role="dialog" 
    	aria-labelledby="gridSystemModalLabel">
    </div>

    <div class="modal fade payment_modal" tabindex="-1" role="dialog" 
        aria-labelledby="gridSystemModalLabel">
    </div>

    <div class="modal fade edit_payment_modal" tabindex="-1" role="dialog" 
        aria-labelledby="gridSystemModalLabel">
    </div>

    @include('purchase.partials.update_purchase_status_modal')

</section>

<section id="receipt_section" class="print_section"></section>

<!-- /.content -->
@stop
@section('javascript')
<script src="{{ asset('js/purchase.js?v=' . $asset_v . '-sales-order-column') }}"></script>
<script src="{{ asset('js/payment.js?v=' . $asset_v) }}"></script>
<script>
    var savedPurchaseFilters = {};
    try {
        savedPurchaseFilters = JSON.parse(localStorage.getItem('purchase_list_filters') || '{}');
    } catch (e) {
        savedPurchaseFilters = {};
    }

    var savedPurchaseDateRange = savedPurchaseFilters['#purchase_list_filter_date_range'] || '';
    var purchaseDateRangeSettings = $.extend({}, dateRangeSettings);
    var savedPurchaseStart = null;
    var savedPurchaseEnd = null;
    if (savedPurchaseDateRange) {
        var savedPurchaseDates = savedPurchaseDateRange.split(' ~ ');
        savedPurchaseStart = moment(savedPurchaseDates[0], moment_date_format, true);
        savedPurchaseEnd = moment(savedPurchaseDates[1], moment_date_format, true);
        if (savedPurchaseStart.isValid() && savedPurchaseEnd.isValid()) {
            purchaseDateRangeSettings.startDate = savedPurchaseStart;
            purchaseDateRangeSettings.endDate = savedPurchaseEnd;
        }
    }

    //Date range as a button
    $('#purchase_list_filter_date_range').daterangepicker(
        purchaseDateRangeSettings,
        function (start, end) {
            $('#purchase_list_filter_date_range').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
           purchase_table.ajax.reload();
        }
    );
    if (savedPurchaseDateRange && savedPurchaseStart.isValid() && savedPurchaseEnd.isValid()) {
        $('#purchase_list_filter_date_range').val(savedPurchaseDateRange);
        $('#purchase_list_filter_date_range').data('daterangepicker')
            .setStartDate(savedPurchaseStart).setEndDate(savedPurchaseEnd);
    }
    var savePurchaseDateRange = function(value) {
        savedPurchaseFilters['#purchase_list_filter_date_range'] = value;
        localStorage.setItem('purchase_list_filters', JSON.stringify(savedPurchaseFilters));
    };
    $('#purchase_list_filter_date_range').on('apply.daterangepicker', function(ev, picker) {
        $(this).val(picker.startDate.format(moment_date_format) + ' ~ ' + picker.endDate.format(moment_date_format));
        savePurchaseDateRange($(this).val());
    });
    $('#purchase_list_filter_date_range').on('cancel.daterangepicker', function(ev, picker) {
        $('#purchase_list_filter_date_range').val('');
        savePurchaseDateRange('');
        purchase_table.ajax.reload();
    });

    $(document).on('click', '.update_status', function(e){
        e.preventDefault();
        $('#update_purchase_status_form').find('#status').val($(this).data('status'));
        $('#update_purchase_status_form').find('#purchase_id').val($(this).data('purchase_id'));
        $('#update_purchase_status_modal').modal('show');
    });

    $(document).on('submit', '#update_purchase_status_form', function(e){
        e.preventDefault();
        var form = $(this);
        var data = form.serialize();

        $.ajax({
            method: 'POST',
            url: $(this).attr('action'),
            dataType: 'json',
            data: data,
            beforeSend: function(xhr) {
                __disable_submit_button(form.find('button[type="submit"]'));
            },
            success: function(result) {
                if (result.success == true) {
                    $('#update_purchase_status_modal').modal('hide');
                    toastr.success(result.msg);
                    purchase_table.ajax.reload();
                    $('#update_purchase_status_form')
                        .find('button[type="submit"]')
                        .attr('disabled', false);
                } else {
                    toastr.error(result.msg);
                }
            },
        });
    });
</script>
	
@endsection
