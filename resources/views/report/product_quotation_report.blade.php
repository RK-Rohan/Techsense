@extends('layouts.app')
@section('title', __('lang_v1.product_quotation_report'))

@section('content')
<section class="content-header no-print">
    <h1>{{ __('lang_v1.product_quotation_report') }}</h1>
</section>

<section class="content no-print">
    <div class="row">
        <div class="col-md-12">
            @component('components.filters', ['title' => __('report.filters')])
                {!! Form::open(['url' => action([\App\Http\Controllers\ReportController::class, 'getProductQuotationReport']), 'method' => 'get', 'id' => 'product_quotation_report_form']) !!}
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('search_product', __('lang_v1.search_product') . ':') !!}
                            <div class="input-group">
                                <span class="input-group-addon"><i class="fa fa-search"></i></span>
                                <input type="hidden" id="variation_id" value="">
                                {!! Form::text('search_product', null, ['class' => 'form-control', 'id' => 'search_product', 'placeholder' => __('lang_v1.search_product_placeholder')]) !!}
                            </div>
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('customer_id', __('contact.customer') . ':') !!}
                            {!! Form::select('customer_id', $customers, null, ['class' => 'form-control select2', 'placeholder' => __('lang_v1.all')]) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('psr_customer_group_id', __('lang_v1.customer_group_name') . ':') !!}
                            {!! Form::select('customer_group_id', $customer_group, null, ['class' => 'form-control select2', 'style' => 'width:100%', 'id' => 'psr_customer_group_id']) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('location_id', __('purchase.business_location') . ':') !!}
                            {!! Form::select('location_id', $business_locations, null, ['class' => 'form-control select2', 'placeholder' => __('lang_v1.all')]) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('category_id', __('product.category') . ':') !!}
                            {!! Form::select('category_id', $categories, null, ['class' => 'form-control select2', 'id' => 'psr_filter_category_id', 'placeholder' => __('lang_v1.all')]) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('brand_id', __('product.brand') . ':') !!}
                            {!! Form::select('brand_id', $brands, null, ['class' => 'form-control select2', 'id' => 'psr_filter_brand_id', 'placeholder' => __('lang_v1.all')]) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('product_sr_date_filter', __('report.date_range') . ':') !!}
                            {!! Form::text('date_range', null, ['class' => 'form-control', 'id' => 'product_sr_date_filter', 'placeholder' => __('lang_v1.select_a_date_range'), 'readonly']) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        {!! Form::label('product_sr_start_time', __('lang_v1.time_range') . ':') !!}
                        <div class="form-group">
                            {!! Form::text('start_time', '12:00 AM', ['class' => 'form-control width-50 f-left', 'id' => 'product_sr_start_time']) !!}
                            {!! Form::text('end_time', '11:59 PM', ['class' => 'form-control width-50 f-left', 'id' => 'product_sr_end_time']) !!}
                        </div>
                    </div>
                {!! Form::close() !!}
            @endcomponent
        </div>
    </div>

    @component('components.widget', ['class' => 'box-primary'])
        <div class="table-responsive">
            <table class="table table-bordered table-striped" id="product_quotation_report_table" style="width:100%">
                <thead>
                    <tr>
                        <th>@lang('sale.product')</th>
                        <th>@lang('product.sku')</th>
                        <th id="pqr_product_custom_field1">{{ $product_custom_field1 }}</th>
                        <th id="pqr_product_custom_field2">{{ $product_custom_field2 }}</th>
                        <th>@lang('sale.customer_name')</th>
                        <th>@lang('lang_v1.contact_id')</th>
                        <th>@lang('lang_v1.quotation_no')</th>
                        <th>@lang('messages.date')</th>
                        <th>@lang('sale.qty')</th>
                        <th>@lang('sale.unit_price')</th>
                        <th>@lang('sale.discount')</th>
                        <th>@lang('sale.tax')</th>
                        <th>@lang('sale.price_inc_tax')</th>
                        <th>@lang('sale.total')</th>
                    </tr>
                </thead>
                <tfoot>
                    <tr class="bg-gray font-17 footer-total text-center">
                        <td colspan="8"><strong>@lang('sale.total'):</strong></td>
                        <td id="pqr_footer_quantity"></td>
                        <td></td><td></td>
                        <td id="pqr_footer_tax"></td>
                        <td></td>
                        <td><span class="display_currency" id="pqr_footer_subtotal" data-currency_symbol="true"></span></td>
                    </tr>
                </tfoot>
            </table>
        </div>
    @endcomponent
</section>

<div class="modal fade view_register" tabindex="-1" role="dialog" aria-labelledby="gridSystemModalLabel"></div>
@endsection

@section('javascript')
    <script>
        $(function () {
            $('#search_product').autocomplete({
                source: function (request, response) {
                    $.ajax({
                        url: '/purchases/get_products?check_enable_stock=false',
                        dataType: 'json',
                        data: {term: request.term},
                        success: function (data) {
                            response($.map(data, function (product) {
                                return product.variation_id ? {label: product.text, value: product.variation_id} : false;
                            }));
                        },
                    });
                },
                minLength: 2,
                select: function (event, ui) {
                    $('#variation_id').val(ui.item.value).trigger('change');
                    event.preventDefault();
                    $(this).val(ui.item.label);
                },
                focus: function (event, ui) {
                    event.preventDefault();
                    $(this).val(ui.item.label);
                },
            });

            var table = $('#product_quotation_report_table').DataTable({
                processing: true,
                serverSide: true,
                aaSorting: [[6, 'desc']],
                ajax: {
                    url: '{{ action([\App\Http\Controllers\ReportController::class, 'getProductQuotationReport']) }}',
                    data: function (d) {
                        var start = '';
                        var end = '';
                        if ($('#product_sr_date_filter').val()) {
                            var picker = $('#product_sr_date_filter').data('daterangepicker');
                            start = moment(picker.startDate.format('YYYY-MM-DD') + ' ' + $('#product_sr_start_time').val(), 'YYYY-MM-DD ' + moment_time_format).format('YYYY-MM-DD HH:mm');
                            end = moment(picker.endDate.format('YYYY-MM-DD') + ' ' + $('#product_sr_end_time').val(), 'YYYY-MM-DD ' + moment_time_format).format('YYYY-MM-DD HH:mm');
                        }
                        d.start_date = start;
                        d.end_date = end;
                        d.variation_id = $('#variation_id').val();
                        d.customer_id = $('#product_quotation_report_form #customer_id').val();
                        d.location_id = $('#product_quotation_report_form #location_id').val();
                        d.category_id = $('#psr_filter_category_id').val();
                        d.brand_id = $('#psr_filter_brand_id').val();
                        d.customer_group_id = $('#psr_customer_group_id').val();
                    },
                },
                columns: [
                    {data: 'product_name', name: 'p.name'},
                    {data: 'sub_sku', name: 'v.sub_sku'},
                    {data: 'product_custom_field1', name: 'p.product_custom_field1', visible: $('#pqr_product_custom_field1').text().trim().length > 0},
                    {data: 'product_custom_field2', name: 'p.product_custom_field2', visible: $('#pqr_product_custom_field2').text().trim().length > 0},
                    {data: 'customer', name: 'c.name'},
                    {data: 'contact_id', name: 'c.contact_id'},
                    {data: 'invoice_no', name: 't.invoice_no'},
                    {data: 'transaction_date', name: 't.transaction_date'},
                    {data: 'sell_qty', name: 'transaction_sell_lines.quantity'},
                    {data: 'unit_price', name: 'transaction_sell_lines.unit_price_before_discount'},
                    {data: 'discount_amount', name: 'transaction_sell_lines.line_discount_amount'},
                    {data: 'tax', name: 'tax_rates.name'},
                    {data: 'unit_sale_price', name: 'transaction_sell_lines.unit_price_inc_tax'},
                    {data: 'subtotal', name: 'subtotal', searchable: false},
                ],
                fnDrawCallback: function () {
                    $('#pqr_footer_subtotal').text(sum_table_col($('#product_quotation_report_table'), 'row_subtotal'));
                    $('#pqr_footer_quantity').html(__sum_stock($('#product_quotation_report_table'), 'sell_qty'));
                    $('#pqr_footer_tax').html(__sum_stock($('#product_quotation_report_table'), 'tax', 'left'));
                    __currency_convert_recursively($('#product_quotation_report_table'));
                },
            });

            $('#product_sr_date_filter').daterangepicker(dateRangeSettings, function (start, end) {
                $('#product_sr_date_filter').val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
                table.ajax.reload();
            });
            $('#product_sr_date_filter').on('cancel.daterangepicker', function () {
                $(this).val('');
                table.ajax.reload();
            });
            $('#product_sr_start_time, #product_sr_end_time').datetimepicker({format: moment_time_format, ignoreReadonly: true})
                .on('dp.change', function () { table.ajax.reload(); });
            $('#product_quotation_report_form select').on('change', function () { table.ajax.reload(); });
            $('#product_quotation_report_form #variation_id').on('change', function () { table.ajax.reload(); });
            $('#product_quotation_report_form #search_product').on('keyup', function () {
                if (!$(this).val().trim()) {
                    $('#variation_id').val('').trigger('change');
                }
            });
        });
    </script>
@endsection
