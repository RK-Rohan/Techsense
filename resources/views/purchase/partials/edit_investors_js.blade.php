<script>
    //Several investors can fund one purchase, each with their own amount.
    //Saved rows are rendered with the page; later rows come from the template.
    var investor_index = $('#purchase_investors_table tbody tr').length;
    function add_purchase_investor_row() {
      var html = $.trim($('#purchase_investor_row_template').html()).replace(/__index__/g, investor_index++);
      var row = $(html).appendTo('#purchase_investors_table tbody');
      row.find('.investor-select').select2({width: '100%'});
    }
    function update_purchase_investors_total() {
      var total = 0;
      $('#purchase_investors_table .investor-amount').each(function() {
        total += __read_number($(this));
      });
      $('#purchase_investors_total').text(__number_f(total));
    }
    $(function() {
      $('#purchase_investors_table tbody .investor-select').select2({width: '100%'});
      update_purchase_investors_total();
    });
    $(document).on('click', '#add_purchase_investor', add_purchase_investor_row);
    $(document).on('click', '.remove-purchase-investor', function() {
      $(this).closest('tr').remove();
      if (!$('#purchase_investors_table tbody tr').length) {
        add_purchase_investor_row();
      }
      update_purchase_investors_total();
    });
    $(document).on('change keyup', '.investor-amount', update_purchase_investors_total);
</script>
