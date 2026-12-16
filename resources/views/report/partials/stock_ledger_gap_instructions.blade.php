@if($gap_class === 'phantom' || $gap_class === 'screen_high')
<ol>
    <li>@lang('report.gap_inst_confirm_count')</li>
    <li>@lang('report.gap_inst_not_physical_align')</li>
    <li>@lang('report.gap_inst_physical_add_purchase')</li>
    <li>@lang('report.gap_inst_no_adj_when_sellable_zero')</li>
</ol>
@elseif($gap_class === 'screen_low')
<ol>
    <li>@lang('report.gap_inst_prefer_align')</li>
    <li>@lang('report.gap_inst_check_transfer_sale')</li>
</ol>
@elseif($gap_class === 'poisoned_lots')
<ol>
    <li>@lang('report.gap_inst_poisoned_history')</li>
    <li>@lang('report.gap_inst_poisoned_repair_lots')</li>
    <li>@lang('report.gap_inst_poisoned_then_align')</li>
</ol>
@else
<p>@lang('report.stock_ledger_no_gaps')</p>
@endif
