@php
  $key = 'tb-node-'.$node->id;
  $isType = !empty($node->is_primary_type);
  $hasChildren = !empty($node->children_nodes);
  $hasTransactions = !$isType && !empty($node->has_direct_postings);
  $hasToggle = $hasChildren || $hasTransactions;
  $netOpening = \Modules\Accounting\Utils\TrialBalanceCalculator::subtract($node->opening_debit, $node->opening_credit);
  $netClosing = \Modules\Accounting\Utils\TrialBalanceCalculator::subtract($node->closing_debit, $node->closing_credit);
  $zero = \Modules\Accounting\Utils\TrialBalanceCalculator::compare($netOpening, '0') === 0 && \Modules\Accounting\Utils\TrialBalanceCalculator::compare($node->period_debit, '0') === 0 && \Modules\Accounting\Utils\TrialBalanceCalculator::compare($node->period_credit, '0') === 0;
@endphp
<tr class="tb-row {{ $isType ? 'tb-primary type-row' : 'account-row' }}" data-node="{{ $node->id }}" data-parent="{{ $parentId ?? '' }}" data-level="{{ $level }}" data-zero="{{ $zero ? '1' : '0' }}" @if(!$isType && $level > 0) style="display:none" @endif @if(!$isType && $level === 0) style="display:none" @endif @if(!$isType) data-account-id="{{ $node->id }}" data-transactions-url="{{ $hasTransactions ? route('accounting.trialBalance.transactions', ['account' => $node->id]) : '' }}" @endif>
  <td>{{ $node->gl_code ?: '—' }}</td>
  <td class="tb-name" style="padding-left:{{ 8 + ($level * 20) }}px">
    @if($hasToggle)<button type="button" class="tb-toggle" aria-expanded="false" aria-label="Expand {{ $node->name }}"><i class="fa fa-chevron-right"></i></button>@else<span style="display:inline-block;width:28px"></span>@endif
    <strong>{{ $node->name }}</strong>
  </td>
  <td class="tb-amount">@if(\Modules\Accounting\Utils\TrialBalanceCalculator::compare($netOpening, '0') > 0) D @format_currency($netOpening) @elseif(\Modules\Accounting\Utils\TrialBalanceCalculator::compare($netOpening, '0') < 0) C @format_currency(\Modules\Accounting\Utils\TrialBalanceCalculator::subtract('0', $netOpening)) @else — @endif</td>
  <td class="tb-amount">@if($node->period_debit) @format_currency($node->period_debit) @else — @endif</td>
  <td class="tb-amount">@if($node->period_credit) @format_currency($node->period_credit) @else — @endif</td>
  <td class="tb-amount">@if(\Modules\Accounting\Utils\TrialBalanceCalculator::compare($netClosing, '0') > 0) D @format_currency($netClosing) @elseif(\Modules\Accounting\Utils\TrialBalanceCalculator::compare($netClosing, '0') < 0) C @format_currency(\Modules\Accounting\Utils\TrialBalanceCalculator::subtract('0', $netClosing)) @else — @endif</td>
</tr>
@if($hasTransactions)
<tr class="tb-transactions" id="tx-{{ $node->id }}" data-parent="{{ $node->id }}" hidden><td colspan="6"><div class="tb-loader">Transactions load when expanded.</div></td></tr>
@endif
@foreach($node->children_nodes as $child)
  @include('accounting::report.partials.trial_balance_node', ['node' => $child, 'level' => $level + 1, 'parentId' => $node->id])
@endforeach
