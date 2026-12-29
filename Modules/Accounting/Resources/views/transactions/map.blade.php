<div class="modal-dialog modal-lg no-print" role="document">
    {!! Form::open(['url' => action([\Modules\Accounting\Http\Controllers\TransactionController::class, 'saveMap']), 'method' => 'POST', 'id' => 'save_accounting_map']) !!}
    <input type="hidden" name="type" id="transaction_type" value="{{ $type }}">
    <input type="hidden" name="id" value="{{ $id }}">
    <div class="modal-content">
        <div class="modal-header">
            <button type="button" class="close no-print" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
            <h4 class="modal-title">Journal mapping: {{ $title }}</h4>
            <small>{{ @format_datetime($date) }}</small>
        </div>
        <div class="modal-body">
            <p class="text-muted">Add every debit and credit line. The journal must balance before it can be saved.</p>
            <div class="table-responsive">
                <table class="table table-bordered" id="journal-mapping-lines">
                    <thead><tr><th style="width:42%">Account</th><th style="width:18%">Debit / Credit</th><th style="width:25%">Amount</th><th style="width:15%"></th></tr></thead>
                    <tbody>
                    @foreach($lines as $index => $line)
                        <tr>
                            <td><select class="form-control" name="lines[{{ $index }}][accounting_account_id]" required>
                                <option value="">Select account</option>
                                @foreach($accounts as $account)<option value="{{ $account->id }}" {{ (int) $line->accounting_account_id === (int) $account->id ? 'selected' : '' }}>{{ $account->gl_code }} — {{ $account->name }}</option>@endforeach
                            </select></td>
                            <td><select class="form-control" name="lines[{{ $index }}][type]" required><option value="debit" {{ $line->type === 'debit' ? 'selected' : '' }}>Debit</option><option value="credit" {{ $line->type === 'credit' ? 'selected' : '' }}>Credit</option></select></td>
                            <td><input class="form-control journal-amount" type="number" min="0.0001" step="0.0001" name="lines[{{ $index }}][amount]" value="{{ $line->amount }}" required></td>
                            <td><button type="button" class="btn btn-danger btn-xs remove-journal-line">Remove</button></td>
                        </tr>
                    @endforeach
                    </tbody>
                    <tfoot><tr><th colspan="2" class="text-right">Debit total</th><th id="journal-debit-total">0.00</th><th></th></tr><tr><th colspan="2" class="text-right">Credit total</th><th id="journal-credit-total">0.00</th><th></th></tr></tfoot>
                </table>
            </div>
            <button type="button" class="btn btn-default" id="add-journal-line"><i class="fa fa-plus"></i> Add line</button>
            <div class="form-group" style="margin-top:15px">
                {!! Form::label('description', __('lang_v1.description').':') !!}
                {!! Form::textarea('description', $note, ['class' => 'form-control', 'rows' => 2, 'maxlength' => 2000]) !!}
            </div>
            <div class="alert alert-warning" id="journal-balance-status" style="margin-bottom:0"></div>
        </div>
        <div class="modal-footer">
            <button type="submit" class="btn btn-primary" id="save-journal-mapping">Save balanced journal</button>
            <button type="button" class="btn btn-default" data-dismiss="modal">@lang('messages.cancel')</button>
        </div>
    </div>
    {!! Form::close() !!}
</div>

<script>
(function () {
    var form = document.getElementById('save_accounting_map');
    if (!form) return;
    var body = document.querySelector('#journal-mapping-lines tbody');
    var accountOptions = @json($accountOptions);
    function totals() {
        var debit = 0, credit = 0;
        body.querySelectorAll('tr').forEach(function (row) {
            var amount = parseFloat(row.querySelector('.journal-amount').value || 0);
            if (row.querySelector('select[name$="[type]"]').value === 'debit') debit += amount; else credit += amount;
        });
        document.getElementById('journal-debit-total').textContent = debit.toFixed(2);
        document.getElementById('journal-credit-total').textContent = credit.toFixed(2);
        var balanced = Math.abs(debit - credit) < 0.00005 && body.children.length >= 2 && debit > 0;
        var status = document.getElementById('journal-balance-status');
        status.className = 'alert ' + (balanced ? 'alert-success' : 'alert-warning');
        status.textContent = balanced ? 'Balanced. Debits equal credits.' : 'Not balanced yet. Add or edit lines until debit equals credit.';
        document.getElementById('save-journal-mapping').disabled = !balanced;
    }
    function addLine() {
        var index = Date.now() + Math.floor(Math.random() * 1000);
        var row = document.createElement('tr');
        row.innerHTML = '<td><select class="form-control" name="lines[' + index + '][accounting_account_id]" required></select></td>' +
            '<td><select class="form-control" name="lines[' + index + '][type]" required><option value="debit">Debit</option><option value="credit">Credit</option></select></td>' +
            '<td><input class="form-control journal-amount" type="number" min="0.0001" step="0.0001" name="lines[' + index + '][amount]" required></td>' +
            '<td><button type="button" class="btn btn-danger btn-xs remove-journal-line">Remove</button></td>';
        var select = row.querySelector('select[name$="[accounting_account_id]"]');
        var placeholder = document.createElement('option');
        placeholder.value = ''; placeholder.textContent = 'Select account'; select.appendChild(placeholder);
        accountOptions.forEach(function (account) {
            var option = document.createElement('option'); option.value = account.id; option.textContent = account.label; select.appendChild(option);
        });
        body.appendChild(row);
        totals();
    }
    document.getElementById('add-journal-line').addEventListener('click', addLine);
    body.addEventListener('click', function (event) {
        if (event.target.classList.contains('remove-journal-line')) { event.target.closest('tr').remove(); totals(); }
    });
    body.addEventListener('input', totals);
    body.addEventListener('change', totals);
    totals();
})();
</script>
