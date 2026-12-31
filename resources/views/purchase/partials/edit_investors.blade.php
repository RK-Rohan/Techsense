        <div class="row">
          <div class="col-sm-6">
            <table class="table table-condensed" id="purchase_investors_table">
              <thead>
                <tr>
                  <th>{{ __('lang_v1.investor_name') }}</th>
                  <th style="width: 35%;">Investor Amount</th>
                  <th style="width: 40px;"></th>
                </tr>
              </thead>
              <tbody>
                @forelse($purchase_investors as $purchase_investor)
                  @include('purchase.partials.investor_row', ['index' => $loop->index, 'investor_id' => $purchase_investor->investor_id, 'amount' => $purchase_investor->amount])
                @empty
                  @include('purchase.partials.investor_row', ['index' => 0])
                @endforelse
              </tbody>
              <tfoot>
                <tr>
                  <td>
                    <button type="button" class="btn btn-default btn-xs" id="add_purchase_investor"><i class="fa fa-plus"></i> Add investor</button>
                  </td>
                  <td><strong>Total: <span id="purchase_investors_total">0.00</span></strong></td>
                  <td></td>
                </tr>
              </tfoot>
            </table>
            <script type="text/template" id="purchase_investor_row_template">
              @include('purchase.partials.investor_row', ['index' => '__index__'])
            </script>
          </div>
          <div class="col-sm-6">
            <div class="form-group">
              {!! Form::label('supplier_note', __('lang_v1.supplier_note') . ':') !!}
              {!! Form::textarea('supplier_note', $purchase->supplier_note, ['class' => 'form-control', 'rows' => 3, 'placeholder' => __('lang_v1.supplier_note')]); !!}
            </div>
          </div>
        </div>
