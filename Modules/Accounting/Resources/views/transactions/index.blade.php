@extends('layouts.app')

@section('title', __('accounting::lang.transactions'))

@section('content')

    @include('accounting::layouts.nav')

    <!-- Content Header (Page header) -->
    <section class="content-header">
        <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">@lang('accounting::lang.transactions')</h1>
    </section>

    <!-- Main content -->
    <section class="content">
        <div class="row">
            <div class="col-xs-12">
                {{-- <div class="col-xs-12 pos-tab-container"> --}}
                @component('components.widget', ['class' => 'pos-tab-container'])
                    <div class="col-lg-2 col-md-2 col-sm-2 col-xs-2 pos-tab-menu tw-rounded-lg">
                        <div class="list-group">
                            <a href="#"
                                class="list-group-item text-center tw-font-bold tw-text-sm md:tw-text-base active">@lang('sale.sale')</a>
                            <a href="#"
                                class="list-group-item text-center tw-font-bold tw-text-sm md:tw-text-base">@lang('accounting::lang.sales_payments')</a>
                            <a href="#"
                                class="list-group-item text-center tw-font-bold tw-text-sm md:tw-text-base">@lang('purchase.purchases')</a>
                            <a href="#"
                                class="list-group-item text-center tw-font-bold tw-text-sm md:tw-text-base">@lang('accounting::lang.purchase_payments')</a>
                            <a href="#"
                                class="list-group-item text-center tw-font-bold tw-text-sm md:tw-text-base">@lang('accounting::lang.expenses')</a>
                        </div>
                    </div>
                    <div class="col-lg-10 col-md-10 col-sm-10 col-xs-10 pos-tab">
                        @include('accounting::transactions.partials.sales')
                    </div>
                    <div class="col-lg-10 col-md-10 col-sm-10 col-xs-10 pos-tab">
                        @include('accounting::transactions.partials.payments', [
                            'id' => 'sell_payment_table',
                        ])
                    </div>
                    <div class="col-lg-10 col-md-10 col-sm-10 col-xs-10 pos-tab">
                        @include('accounting::transactions.partials.purchases')
                    </div>
                    <div class="col-lg-10 col-md-10 col-sm-10 col-xs-10 pos-tab">
                        @include('accounting::transactions.partials.payments', [
                            'id' => 'purchase_payment_table',
                        ])
                    </div>
                    <div class="col-lg-10 col-md-10 col-sm-10 col-xs-10 pos-tab">
                        @include('accounting::transactions.partials.expenses')
                    </div>
                </div>
            @endcomponent
        </div>
        </div>

    </section>
    <!-- /.content -->
@stop

@section('javascript')
    @include('accounting::accounting.common_js')
    <script type="text/javascript">
        // Keep the purchases filters across reloads (including post-update
        // DataTable refreshes) and restore the selected range on page visits.
        var purchaseFilterStorageKey = 'accounting_transactions_purchase_filters';
        var purchaseFilterStorage = {
            get: function() {
                try {
                    return JSON.parse(sessionStorage.getItem(purchaseFilterStorageKey) || '{}');
                } catch (error) {
                    return {};
                }
            },
            save: function() {
                var filters = {};
                $.each([
                    'purchase_list_filter_location_id',
                    'purchase_list_filter_supplier_id',
                    'purchase_list_filter_status',
                    'purchase_list_filter_payment_status',
                    'purchase_list_filter_date_range'
                ], function(index, id) {
                    filters[id] = $('#' + id).val() || '';
                });
                sessionStorage.setItem(purchaseFilterStorageKey, JSON.stringify(filters));
            }
        };

        $(document).ready(function() {
            var sell_table, sell_payment_table, purchase_table, purchase_payment_table, transaction_expense_table;

            function applyAccountingDateRange($input, table) {
                $input.daterangepicker(dateRangeSettings, function(start, end) {
                    $input.val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
                    table.ajax.reload();
                });
                $input.on('cancel.daterangepicker', function() {
                    $input.val('');
                    table.ajax.reload();
                });
            }
            function addDateRange(data, selector) {
                var $input = $(selector);
                if ($input.length && $input.val() && $input.data('daterangepicker')) {
                    data.start_date = $input.data('daterangepicker').startDate.format('YYYY-MM-DD');
                    data.end_date = $input.data('daterangepicker').endDate.format('YYYY-MM-DD');
                }
            }
            applyAccountingDateRange($('#accounting_sell_date_range'), {ajax:{reload:function(){if(sell_table)sell_table.ajax.reload();}}});
            applyAccountingDateRange($('#sell_payment_table_date_range'), {ajax:{reload:function(){if(sell_payment_table)sell_payment_table.ajax.reload();}}});
            applyAccountingDateRange($('#purchase_payment_table_date_range'), {ajax:{reload:function(){if(purchase_payment_table)purchase_payment_table.ajax.reload();}}});
            applyAccountingDateRange($('#accounting_expense_date_range'), {ajax:{reload:function(){if(transaction_expense_table)transaction_expense_table.ajax.reload();}}});
            var savedPurchaseFilters = purchaseFilterStorage.get();
            var savedPurchaseStart = null;
            var savedPurchaseEnd = null;
            $.each(savedPurchaseFilters, function(id, value) {
                var $filter = $('#' + id);
                if ($filter.length && id !== 'purchase_list_filter_date_range') {
                    $filter.val(value).trigger('change');
                }
            });

            var $purchaseDateRange = $('#purchase_list_filter_date_range');
            var savedDateRange = savedPurchaseFilters.purchase_list_filter_date_range;
            if (savedDateRange) {
                var savedDates = savedDateRange.split(' ~ ');
                savedPurchaseStart = moment(savedDates[0], moment_date_format, true);
                savedPurchaseEnd = moment(savedDates[1], moment_date_format, true);
                if (savedPurchaseStart.isValid() && savedPurchaseEnd.isValid()) {
                    dateRangeSettings.startDate = savedPurchaseStart;
                    dateRangeSettings.endDate = savedPurchaseEnd;
                    $purchaseDateRange.val(savedDateRange);
                }
            }
            $purchaseDateRange.daterangepicker(dateRangeSettings, function(start, end) {
                $purchaseDateRange.val(start.format(moment_date_format) + ' ~ ' + end.format(moment_date_format));
                purchaseFilterStorage.save();
                if (purchase_table) {
                    purchase_table.ajax.reload();
                }
            });
            if (savedPurchaseStart && savedPurchaseEnd && savedPurchaseStart.isValid() && savedPurchaseEnd.isValid()) {
                $purchaseDateRange.val(savedDateRange);
                $purchaseDateRange.data('daterangepicker')
                    .setStartDate(savedPurchaseStart).setEndDate(savedPurchaseEnd);
            }
            $purchaseDateRange.on('cancel.daterangepicker', function() {
                $purchaseDateRange.val('');
                purchaseFilterStorage.save();
                if (purchase_table) {
                    purchase_table.ajax.reload();
                }
            });

            $(document).on('change', [
                '#purchase_list_filter_location_id',
                '#purchase_list_filter_supplier_id',
                '#purchase_list_filter_status',
                '#purchase_list_filter_payment_status'
            ].join(', '), function() {
                purchaseFilterStorage.save();
            });

            function loadSales() {
                if (sell_table) return;

                sell_table = $('#sell_table').DataTable({
                    processing: true,
                    serverSide: true,
                    aaSorting: [
                        [1, 'desc']
                    ],
                    "ajax": {
                        "url": base_path + "/accounting/transactions?type=sell&datatable=sell",
                        "data": function(d) {
                            addDateRange(d, '#accounting_sell_date_range');
                            if ($('#sell_list_filter_date_range').val()) {
                                var start = $('#sell_list_filter_date_range').data('daterangepicker')
                                    .startDate.format('YYYY-MM-DD');
                                var end = $('#sell_list_filter_date_range').data('daterangepicker').endDate
                                    .format('YYYY-MM-DD');
                                d.start_date = start;
                                d.end_date = end;
                            }
                            d.is_direct_sale = 1;

                            d.location_id = $('#sell_list_filter_location_id').val();
                            d.customer_id = $('#sell_list_filter_customer_id').val();
                            d.payment_status = $('#sell_list_filter_payment_status').val();
                            d.created_by = $('#created_by').val();
                            d.sales_cmsn_agnt = $('#sales_cmsn_agnt').val();
                            d.service_staffs = $('#service_staffs').val();

                            if ($('#shipping_status').length) {
                                d.shipping_status = $('#shipping_status').val();
                            }

                            if ($('#sell_list_filter_source').length) {
                                d.source = $('#sell_list_filter_source').val();
                            }

                            if ($('#only_subscriptions').is(':checked')) {
                                d.only_subscriptions = 1;
                            }

                            d = __datatable_ajax_callback(d);
                        }
                    },
                    scrollY: "75vh",
                    scrollX: true,
                    scrollCollapse: true,
                    columns: [{
                            data: 'action',
                            name: 'action',
                            orderable: false,
                            "searchable": false
                        },
                        {
                            data: 'transaction_date',
                            name: 'transaction_date'
                        },
                        {
                            data: 'invoice_no',
                            name: 'invoice_no'
                        },
                        {
                            data: 'conatct_name',
                            name: 'conatct_name'
                        },
                        {
                            data: 'mobile',
                            name: 'contacts.mobile'
                        },
                        {
                            data: 'business_location',
                            name: 'bl.name'
                        },
                        {
                            data: 'payment_status',
                            name: 'payment_status'
                        },
                        {
                            data: 'payment_methods',
                            orderable: false,
                            "searchable": false
                        },
                        {
                            data: 'final_total',
                            name: 'final_total'
                        },
                        {
                            data: 'total_paid',
                            name: 'total_paid',
                            "searchable": false
                        },
                        {
                            data: 'added_by',
                            name: 'u.first_name'
                        },
                        {
                            data: 'additional_notes',
                            name: 'additional_notes'
                        },
                        {
                            data: 'staff_note',
                            name: 'staff_note'
                        }
                    ],
                    "fnDrawCallback": function(oSettings) {
                        __currency_convert_recursively($('#sell_table'));
                    }
                });
            }

            function loadSalesPayments() {
                if (sell_payment_table) return;

                sell_payment_table = $('#sell_payment_table').DataTable({
                    processing: true,
                    serverSide: true,
                    "ajax": {
                        "url": base_path + "/accounting/transactions?transaction_type=sell&datatable=payment",
                        "data": function(d) {
                            addDateRange(d, '#sell_payment_table_date_range');
                            // d.account_id = $('#account_id').val();
                            // var start_date = '';
                            // var endDate = '';
                            // if($('#date_filter').val()){
                            //     var start_date = $('#date_filter').data('daterangepicker').startDate.format('YYYY-MM-DD');
                            //     var endDate = $('#date_filter').data('daterangepicker').endDate.format('YYYY-MM-DD');
                            // }
                            // d.start_date = start_date;
                            // d.end_date = endDate;
                        }
                    },
                    columnDefs: [{
                        "targets": 0,
                        "orderable": false,
                        "searchable": false
                    }],
                    columns: [{
                            data: 'action',
                            name: 'action'
                        },
                        {
                            data: 'paid_on',
                            name: 'paid_on'
                        },
                        {
                            data: 'payment_ref_no',
                            name: 'payment_ref_no'
                        },
                        {
                            data: 'transaction_number',
                            name: 'transaction_number'
                        },
                        {
                            data: 'amount',
                            name: 'amount'
                        },
                        {
                            data: 'type',
                            name: 'T.type'
                        },
                        {
                            data: 'details',
                            name: 'details',
                            "searchable": false
                        },
                    ],
                    "fnDrawCallback": function(oSettings) {
                        __currency_convert_recursively($('#sell_payment_table'));
                    }
                });
            }
            function loadPurchasePayments() {
                if (purchase_payment_table) return;

                purchase_payment_table = $('#purchase_payment_table').DataTable({
                    processing: true,
                    serverSide: true,
                    "ajax": {
                        "url": base_path +
                            "/accounting/transactions?transaction_type=purchase&datatable=payment",
                        "data": function(d) {
                            addDateRange(d, '#purchase_payment_table_date_range');
                            // d.account_id = $('#account_id').val();
                            // var start_date = '';
                            // var endDate = '';
                            // if($('#date_filter').val()){
                            //     var start_date = $('#date_filter').data('daterangepicker').startDate.format('YYYY-MM-DD');
                            //     var endDate = $('#date_filter').data('daterangepicker').endDate.format('YYYY-MM-DD');
                            // }
                            // d.start_date = start_date;
                            // d.end_date = endDate;
                        }
                    },
                    columnDefs: [{
                        "targets": 0,
                        "orderable": false,
                        "searchable": false
                    }],
                    columns: [{
                            data: 'action',
                            name: 'action'
                        },
                        {
                            data: 'paid_on',
                            name: 'paid_on'
                        },
                        {
                            data: 'payment_ref_no',
                            name: 'payment_ref_no'
                        },
                        {
                            data: 'transaction_number',
                            name: 'transaction_number'
                        },
                        {
                            data: 'amount',
                            name: 'amount'
                        },
                        {
                            data: 'type',
                            name: 'T.type'
                        },
                        {
                            data: 'details',
                            name: 'details',
                            "searchable": false
                        },
                    ],
                    "fnDrawCallback": function(oSettings) {
                        __currency_convert_recursively($('#sell_payment_table'));
                    }
                });
            }

            //Purchase table
            function loadPurchases() {
                if (purchase_table) return;

                purchase_table = $('#purchase_table').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: '/accounting/transactions?datatable=purchase',
                        data: function(d) {
                            if ($('#purchase_list_filter_location_id').length) {
                                d.location_id = $('#purchase_list_filter_location_id').val();
                            }
                            if ($('#purchase_list_filter_supplier_id').length) {
                                d.supplier_id = $('#purchase_list_filter_supplier_id').val();
                            }
                            if ($('#purchase_list_filter_payment_status').length) {
                                d.payment_status = $('#purchase_list_filter_payment_status').val();
                            }
                            if ($('#purchase_list_filter_status').length) {
                                d.status = $('#purchase_list_filter_status').val();
                            }

                            var start = '';
                            var end = '';
                            if ($('#purchase_list_filter_date_range').val()) {
                                start = $('input#purchase_list_filter_date_range')
                                    .data('daterangepicker')
                                    .startDate.format('YYYY-MM-DD');
                                end = $('input#purchase_list_filter_date_range')
                                    .data('daterangepicker')
                                    .endDate.format('YYYY-MM-DD');
                            }
                            d.start_date = start;
                            d.end_date = end;

                            d = __datatable_ajax_callback(d);
                        },
                    },
                    aaSorting: [
                        [1, 'desc']
                    ],
                    columns: [{
                            data: 'action',
                            name: 'action',
                            orderable: false,
                            searchable: false
                        },
                        {
                            data: 'transaction_date',
                            name: 'transaction_date'
                        },
                        {
                            data: 'ref_no',
                            name: 'ref_no'
                        },
                        {
                            data: 'location_name',
                            name: 'BS.name'
                        },
                        {
                            data: 'name',
                            name: 'contacts.name'
                        },
                        {
                            data: 'status',
                            name: 'status'
                        },
                        {
                            data: 'payment_status',
                            name: 'payment_status'
                        },
                        {
                            data: 'final_total',
                            name: 'final_total'
                        },
                        {
                            data: 'payment_due',
                            name: 'payment_due',
                            orderable: false,
                            searchable: false
                        },
                        {
                            data: 'added_by',
                            name: 'u.first_name'
                        },
                    ],
                    fnDrawCallback: function(oSettings) {
                        __currency_convert_recursively($('#purchase_table'));
                    }
                });
            }

            $(document).on('submit', "form#save_accounting_map", function(e) {
                e.preventDefault();
                var form = $(this);
                var data = form.serialize();
                transaction_type = $('#transaction_type').val();

                $.ajax({
                    method: 'POST',
                    url: $(this).attr('action'),
                    dataType: 'json',
                    data: data,
                    success: function(result) {
                        if (result.success == true) {
                            $('div.view_modal').modal('hide');
                            toastr.success(result.msg);
                            if (transaction_type == 'sell') {
                                sell_table.ajax.reload();
                            } else if (transaction_type == 'sell_payment') {
                                sell_payment_table.ajax.reload();
                            } else if (transaction_type == 'purchase') {
                                purchaseFilterStorage.save();
                                purchase_table.ajax.reload();
                            } else if (transaction_type == 'purchase_payment') {
                                purchase_payment_table.ajax.reload();
                            } else if (transaction_type == 'expense') {
                                transaction_expense_table.ajax.reload();
                            }
                        } else {
                            toastr.error(result.msg);
                        }
                    },
                });


            });

            // expense_table
            function loadExpenses() {
                if (transaction_expense_table) return;

                transaction_expense_table = $('#transaction_expense_table').DataTable({
                    processing: true,
                    serverSide: true,
                    ajax: {
                        url: '/accounting/transactions?type=expense&datatable=expense',
                        data: function(d) { addDateRange(d, '#accounting_expense_date_range'); },
                    },
                    scrollY: "75vh",
                    scrollX: true,
                    scrollCollapse: true,
                    columns: [{
                            data: 'action',
                            name: 'action',
                            orderable: false,
                            searchable: false
                        },
                        {
                            data: 'transaction_date',
                            name: 'transaction_date'
                        },
                        {
                            data: 'ref_no',
                            name: 'ref_no'
                        },
                        {
                            data: 'recur_details',
                            name: 'recur_details',
                            orderable: false,
                            searchable: false
                        },
                        {
                            data: 'category',
                            name: 'ec.name'
                        },
                        {
                            data: 'sub_category',
                            name: 'esc.name'
                        },
                        {
                            data: 'location_name',
                            name: 'bl.name'
                        },
                        {
                            data: 'payment_status',
                            name: 'payment_status',
                            orderable: false
                        },
                        {
                            data: 'tax',
                            name: 'tr.name'
                        },
                        {
                            data: 'final_total',
                            name: 'final_total'
                        },
                        {
                            data: 'payment_due',
                            name: 'payment_due'
                        },
                        {
                            data: 'expense_for',
                            name: 'expense_for'
                        },
                        {
                            data: 'contact_name',
                            name: 'c.name'
                        },
                        {
                            data: 'additional_notes',
                            name: 'additional_notes'
                        },
                        {
                            data: 'added_by',
                            name: 'usr.first_name'
                        }
                    ],
                    fnDrawCallback: function(oSettings) {
                        __currency_convert_recursively($('#transaction_expense_table'));
                    }
                });
            }

            var loadTab = [loadSales, loadSalesPayments, loadPurchases, loadPurchasePayments, loadExpenses];
            $('.pos-tab-menu .list-group-item').on('click', function() {
                loadTab[$(this).index()]();
                $.fn.dataTable.tables({ visible: true, api: true }).columns.adjust();
            });
            loadSales();
        });
    </script>
@stop
