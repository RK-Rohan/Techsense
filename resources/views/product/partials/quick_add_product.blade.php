<div class="modal-dialog modal-lg" role="document">
  <div class="modal-content">
    {!! Form::open(['url' => action([\App\Http\Controllers\ProductController::class, 'saveQuickProduct']), 'method' => 'post', 'id' => 'quick_add_product_form' ]) !!}

    <div class="modal-header">
      <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
      <h4 class="modal-title" id="modalTitle">@lang( 'product.add_new_product' )</h4>
    </div>
    <div class="modal-body">
      <div class="row">
        <div class="col-md-4">
          <div class="form-group">
            {!! Form::label('name', __('product.product_name') . ':*') !!}
            {!! Form::text('name', $product_name, ['class' => 'form-control', 'required',
            'placeholder' => __('product.product_name')]); !!}
            {!! Form::select('type', ['single' => 'Single', 'variable' => 'Variable'], 'single', ['class' => 'hide', 'id' => 'type']); !!}
          </div>
        </div>

        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('sku', __('product.sku') . ':') !!} @show_tooltip(__('tooltip.sku'))
            {!! Form::text('sku', null, ['class' => 'form-control',
            'placeholder' => __('product.sku')]); !!}
          </div>
        </div>
        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('barcode_type', __('product.barcode_type') . ':*') !!}
            {!! Form::select('barcode_type', $barcode_types, 'C128', ['class' => 'form-control select2', 'required']); !!}
          </div>
        </div>
        <div class="clearfix"></div>

        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('unit_id', __('product.unit') . ':*') !!}
            {!! Form::select('unit_id', $units, null, ['class' => 'form-control select2', 'required']); !!}
          </div>
        </div>

        <div class="col-sm-4 @if(!session('business.enable_sub_units')) hide @endif">
          <div class="form-group">
            {!! Form::label('sub_unit_ids', __('lang_v1.related_sub_units') . ':') !!} @show_tooltip(__('lang_v1.sub_units_tooltip'))

            {!! Form::select('sub_unit_ids[]', [], null, ['class' => 'form-control select2', 'multiple', 'id' => 'sub_unit_ids']); !!}
          </div>
        </div>

        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('brand_id', __('product.brand') . ':') !!}
            <div class="input-group">
              {!! Form::select('brand_id', $brands, null, ['placeholder' => __('messages.please_select'), 'class' => 'form-control select2']); !!}
              <span class="input-group-btn">
                <button type="button" @if(!auth()->user()->can('brand.create')) disabled @endif class="btn btn-default bg-white btn-flat btn-modal" data-href="{{action([\App\Http\Controllers\BrandController::class, 'create'], ['quick_add' => true])}}" title="@lang('brand.add_brand')" data-container=".quick_add_taxonomy_modal"><i class="fa fa-plus-circle text-primary fa-lg"></i></button>
              </span>
            </div>
          </div>
        </div>

        <div class="col-sm-4">
          <div class="form-group">
            <label for="Origin">Origin</label>
            <select name="origin" id="origin" class="form-control select2">
              <option value="">Select Origin</option>
              @foreach($countries as $country)
              <option value="{{ $country->id }}">{{ $country->value}}</option>
              @endforeach
            </select>
          </div>
        </div>

        <div class="clearfix"></div>
        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('category_id', __('product.category') . ':') !!}
            <div class="input-group">
              {!! Form::select('category_id', $categories, null, ['placeholder' => __('messages.please_select'), 'class' => 'form-control select2']); !!}
              <span class="input-group-btn">
                <button type="button" @if(!auth()->user()->can('category.create')) disabled @endif class="btn btn-default bg-white btn-flat btn-modal" data-href="{{action([\App\Http\Controllers\TaxonomyController::class, 'create'], ['type' => 'product', 'quick_add' => true])}}" title="@lang('category.add_category')" data-container=".quick_add_taxonomy_modal"><i class="fa fa-plus-circle text-primary fa-lg"></i></button>
              </span>
            </div>
          </div>
        </div>

        <div class="col-sm-4 @if(!(session('business.enable_category') && session('business.enable_sub_category'))) hide @endif">
          <div class="form-group">
            {!! Form::label('sub_category_id', __('product.sub_category') . ':') !!}
            {!! Form::select('sub_category_id', [], null, ['placeholder' => __('messages.please_select'), 'class' => 'form-control select2']); !!}
          </div>
        </div>

        <div class="col-sm-4">
          <div class="form-group">
            <br>
            <label>
              {!! Form::checkbox('enable_stock', 1, true, ['class' => 'input-icheck', 'id' => 'enable_stock']); !!} <strong>@lang('product.manage_stock')</strong>
            </label>@show_tooltip(__('tooltip.enable_stock')) <p class="help-block"><i>@lang('product.enable_stock_help')</i></p>
          </div>
        </div>
        <div class="clearfix"></div>
        <div class="col-sm-4" id="alert_quantity_div">
          <div class="form-group">
            {!! Form::label('alert_quantity', __('product.alert_quantity') . ':') !!}
            {!! Form::text('alert_quantity', null, ['class' => 'form-control input_number',
            'placeholder' => __('product.alert_quantity'), 'min' => '0']); !!}
          </div>
        </div>
        @if(!empty($common_settings['enable_product_warranty']))
        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('warranty_id', __('lang_v1.warranty') . ':') !!}
            {!! Form::select('warranty_id', $warranties, null, ['class' => 'form-control select2', 'placeholder' => __('messages.please_select')]); !!}
          </div>
        </div>
        @endif
        @if(session('business.enable_product_expiry'))
        @if(session('business.expiry_type') == 'add_expiry')
        @php
        $expiry_period = 12;
        $hide = true;
        @endphp
        @else
        @php
        $expiry_period = null;
        $hide = false;
        @endphp
        @endif
        <div class="col-sm-4 @if($hide) hide @endif">
          <div class="form-group">
            <div class="multi-input">
              {!! Form::label('expiry_period', __('product.expires_in') . ':') !!}<br>
              {!! Form::text('expiry_period', $expiry_period, ['class' => 'form-control pull-left input_number',
              'placeholder' => __('product.expiry_period'), 'style' => 'width:60%;']); !!}
              {!! Form::select('expiry_period_type', ['months'=>__('product.months'), 'days'=>__('product.days'), '' =>__('product.not_applicable') ], 'months', ['class' => 'form-control select2 pull-left', 'style' => 'width:40%;', 'id' => 'expiry_period_type']); !!}
            </div>
          </div>
        </div>
        @endif
        @php
        //The location field is hidden; new products are available at every location.
        $default_location = array_keys($business_locations->toArray());
        @endphp
        <div class="col-sm-4 hide">
          <div class="form-group">
            {!! Form::label('product_locations', __('business.business_locations') . ':') !!} @show_tooltip(__('lang_v1.product_location_help'))
            {!! Form::select('product_locations[]', $business_locations, $default_location, ['class' => 'form-control select2', 'multiple', 'id' => 'product_locations']); !!}
          </div>
        </div>
        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('weight', __('lang_v1.weight') . ':') !!}
            {!! Form::text('weight', null, ['class' => 'form-control', 'placeholder' => __('lang_v1.weight')]); !!}
          </div>
        </div>
        <div class="clearfix"></div>
        <div class="col-sm-8">
            <div class="form-group">
                {!! Form::label('product_description', __('lang_v1.product_description') . ':') !!}
                {{-- {!! Form::textarea('product_description', null, ['class' => 'form-control']) !!} --}}
                <textarea class="form-control" name="product_description1" cols="50" rows="5" id="product_description1"></textarea>
            </div>
        </div>
        <div class="clearfix"></div>
        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('tax', __('product.applicable_tax') . ':') !!}
            {!! Form::select('tax', $taxes, null, ['placeholder' => __('messages.please_select'), 'class' => 'form-control select2'], $tax_attributes); !!}
          </div>
        </div>
        <div class="col-sm-4">
          <div class="form-group">
            {!! Form::label('tax_type', __('product.selling_price_tax_type') . ':*') !!}
            {!! Form::select('tax_type', ['inclusive' => __('product.inclusive'), 'exclusive' => __('product.exclusive')], 'exclusive',
            ['class' => 'form-control select2', 'required']); !!}
          </div>
        </div>
        <div class="col-sm-4">
          <div class="checkbox">
            <br>
            <label>
              {!! Form::checkbox('enable_sr_no', 1, false, ['class' => 'input-icheck']); !!} <strong>@lang('lang_v1.enable_imei_or_sr_no')</strong>
            </label>@show_tooltip(__('lang_v1.tooltip_sr_no'))
          </div>
        </div>
        <div class="clearfix"></div>
        @php
        $custom_labels = json_decode(session('business.custom_labels'), true);
        $product_custom_field1 = !empty($custom_labels['product']['custom_field_1']) ? $custom_labels['product']['custom_field_1'] : __('lang_v1.product_custom_field1');
        $product_custom_field2 = !empty($custom_labels['product']['custom_field_2']) ? $custom_labels['product']['custom_field_2'] : __('lang_v1.product_custom_field2');
        $product_custom_field3 = !empty($custom_labels['product']['custom_field_3']) ? $custom_labels['product']['custom_field_3'] : __('lang_v1.product_custom_field3');
        $product_custom_field4 = !empty($custom_labels['product']['custom_field_4']) ? $custom_labels['product']['custom_field_4'] : __('lang_v1.product_custom_field4');
        @endphp
        <div class="col-sm-4">
          <div class="form-group">
            <br>
            <label>
              {!! Form::checkbox('not_for_selling', 1, false, ['class' => 'input-icheck']); !!} <strong>@lang('lang_v1.not_for_selling')</strong>
            </label> @show_tooltip(__('lang_v1.tooltip_not_for_selling'))
          </div>
        </div>
        <div class="clearfix"></div>
        <div class="col-sm-3">
          <div class="form-group">
            {!! Form::label('product_custom_field1', $product_custom_field1 . ':') !!}
            {!! Form::text('product_custom_field1', null, ['class' => 'form-control', 'placeholder' => $product_custom_field1]); !!}
          </div>
        </div>

        <div class="col-sm-3">
          <div class="form-group">
            {!! Form::label('product_custom_field2', $product_custom_field2 . ':') !!}
            {!! Form::text('product_custom_field2',null, ['class' => 'form-control', 'placeholder' => $product_custom_field2]); !!}
          </div>
        </div>

        <div class="col-sm-3">
          <div class="form-group">
            {!! Form::label('product_custom_field3', $product_custom_field3 . ':') !!}
            {!! Form::text('product_custom_field3', null, ['class' => 'form-control', 'placeholder' => $product_custom_field3]); !!}
          </div>
        </div>

        <div class="col-sm-3">
          <div class="form-group">
            {!! Form::label('product_custom_field4', $product_custom_field4 . ':') !!}
            {!! Form::text('product_custom_field4', null, ['class' => 'form-control', 'placeholder' => $product_custom_field4]); !!}
          </div>
        </div>
        <div class="clearfix"></div>
        @if(!empty($module_form_parts))
        @foreach($module_form_parts as $key => $value)
        @if(!empty($value['template_path']))
        @php
        $template_data = $value['template_data'] ?: [];
        @endphp
        @include($value['template_path'], $template_data)
        @endif
        @endforeach
        @endif
      </div>
      <div class="row">
        <div class="form-group col-sm-11 col-sm-offset-1">
          @include('product.partials.single_product_form_part', ['profit_percent' => $default_profit_percent, 'quick_add' => true ])
        </div>
      </div>
      @if(!empty($product_for) && $product_for == 'pos')
      @include('product.partials.quick_product_opening_stock', ['locations' => $locations])
      @endif
    </div>
    <div class="modal-footer">
      <button type="submit" class="btn btn-primary" id="submit_quick_product">@lang( 'messages.save' )</button>
      <button type="button" class="btn btn-default" data-dismiss="modal">@lang( 'messages.close' )</button>
    </div>

    {!! Form::close() !!}

  </div><!-- /.modal-content -->
</div><!-- /.modal-dialog -->

<!-- Nested modal for adding a brand/category without leaving this popup. -->
<div class="modal fade quick_add_taxonomy_modal" tabindex="-1" role="dialog" aria-labelledby="modalTitle"></div>

<script type="text/javascript">
  $(document).ready(function() {
    $(document).on('hidden.bs.modal', '.quick_add_product_modal', function () {
      destroyProductDescriptionEditor(this);
    });

    //Bootstrap removes the scroll lock of the still-open parent when the
    //nested modal closes; put it back so the product popup stays scrollable.
    $(document).on('hidden.bs.modal', '.quick_add_taxonomy_modal', function () {
      if ($('.quick_add_product_modal').hasClass('in')) {
        $('body').addClass('modal-open');
        // The parent editor can lose its TinyMCE iframe while the nested
        // taxonomy dialog is open. Reinitialize it once the parent is visible.
        setTimeout(function() {
          initProductDescriptionEditor($('.quick_add_product_modal'));
        }, 0);
      }
    });

    //Adds the newly created brand/category to its select and picks it.
    var __append_quick_taxonomy = function(selector, item) {
      var $select = $('.quick_add_product_modal').find(selector);
      if (!$select.length || !item) {
        return;
      }

      $select.append(new Option(item.name, item.id, true, true)).trigger('change');
    };

    $(document).on('submit', 'form#quick_add_category_form', function(e) {
      e.preventDefault();
      var form = $(this);

      $.ajax({
        method: 'POST',
        url: form.attr('action'),
        dataType: 'json',
        data: form.serialize(),
        beforeSend: function(xhr) {
          __disable_submit_button(form.find('button[type="submit"]'));
        },
        success: function(result) {
          if (result.success == true) {
            __append_quick_taxonomy('#category_id', result.data);
            $('div.quick_add_taxonomy_modal').modal('hide');
            toastr.success(result.msg);
          } else {
            toastr.error(result.msg);
          }
        },
      });
    });

    $(document).on('submit', 'form#quick_add_brand_form', function(e) {
      e.preventDefault();
      var form = $(this);

      $.ajax({
        method: 'POST',
        url: form.attr('action'),
        dataType: 'json',
        data: form.serialize(),
        beforeSend: function() {
          __disable_submit_button(form.find('button[type="submit"]'));
        },
        success: function(result) {
          if (result.success == true) {
            __append_quick_taxonomy('#brand_id', result.data);
            $('div.quick_add_taxonomy_modal').modal('hide');
            toastr.success(result.msg);
          } else {
            toastr.error(result.msg);
          }
        },
        complete: function() {
          __enable_submit_button(form.find('button[type="submit"]'));
        }
      });
    });

    initProductDescriptionEditor(this);

    $("form#quick_add_product_form").validate({
      rules: {
        sku: {
          remote: {
            url: "/products/check_product_sku",
            type: "post",
            data: {
              sku: function() {
                return $("#sku").val();
              },
              product_id: function() {
                if ($('#product_id').length > 0) {
                  return $('#product_id').val();
                } else {
                  return '';
                }
              },
            }
          }
        },
        expiry_period: {
          required: {
            depends: function(element) {
              return ($('#expiry_period_type').val().trim() != '');
            }
          }
        }
      },
      messages: {
        sku: {
          remote: LANG.sku_already_exists
        }
      },
      submitHandler: function(form) {

        var form = $("form#quick_add_product_form");
        var url = form.attr('action');
        form.find('button[type="submit"]').attr('disabled', true);
        // Ensure TinyMCE content is synced back to the textarea before serialize
        if (typeof tinymce !== 'undefined' && tinymce.triggerSave) {
          tinymce.triggerSave();
        }
        $.ajax({
          method: "POST",
          url: url,
          dataType: 'json',
          data: $(form).serialize(),
          success: function(data) {
            $('.quick_add_product_modal').modal('hide');
            if (data.success) {
              toastr.success(data.msg);
              if (typeof get_purchase_entry_row !== 'undefined') {
                var selected_location = $('#location_id').val();
                var location_check = true;
                if (data.locations && selected_location && data.locations.indexOf(selected_location) == -1) {
                  location_check = false;
                }
                if (location_check) {
                  get_purchase_entry_row(data.product.id, 0);
                }

              }
              $(document).trigger({
                type: "quickProductAdded",
                'product': data.product,
                'variation': data.variation
              });
            } else {
              toastr.error(data.msg);
            }
          },
          error: function() {
            form.find('button[type="submit"]').attr('disabled', false);
            toastr.error('Failed to save product. Please try again.');
          }
        });
        return false;
      }
    });
  });
</script>
