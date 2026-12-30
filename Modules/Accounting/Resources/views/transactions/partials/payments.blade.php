<div class="pos-tab-content">
    <div class="row">
        <div class="col-sm-4">
            <div class="form-group">
                {!! Form::label($id . '_date_range', __('report.date_range') . ':') !!}
                {!! Form::text($id . '_date_range', null, ['class' => 'form-control accounting-payment-date-range', 'readonly', 'placeholder' => __('lang_v1.select_a_date_range')]) !!}
            </div>
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            {{-- <div class="box">
                <div class="box-body"> --}}
                    <div class="table-responsive">
                    <table class="table table-bordered table-striped" id="{{$id}}">
                        <thead>
                            <tr>
                                <th>@lang('messages.action')</th>
                                <th>@lang('messages.date')</th>
                                <th>@lang('account.payment_ref_no')</th>
                                <th>@lang('account.invoice_ref_no')</th>
                                <th>@lang('sale.amount')</th>
                                <th>@lang('lang_v1.payment_type')</th>
                                <th>@lang( 'lang_v1.description' )</th>
                            </tr>
                        </thead>
                    </table>
                    </div>
                {{-- </div>
            </div> --}}
        </div>
    </div>

</div>
