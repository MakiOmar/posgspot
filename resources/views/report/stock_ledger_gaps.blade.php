@extends('layouts.app')
@section('title', __('report.stock_ledger_gaps'))

@section('content')

<section class="content-header">
    <h1 class="tw-text-xl md:tw-text-3xl tw-font-bold tw-text-black">{{ __('report.stock_ledger_gaps') }}</h1>
    <p class="text-muted">{{ __('report.stock_ledger_gaps_help') }}</p>
</section>

<section class="content">
    <div class="row">
        <div class="col-md-12">
            @component('components.filters', ['title' => __('report.filters')])
                {!! Form::open(['url' => action([\App\Http\Controllers\StockLedgerGapsController::class, 'index']), 'method' => 'get']) !!}
                <div class="col-md-3">
                    <div class="form-group">
                        {!! Form::label('location_id', __('purchase.business_location') . ':') !!}
                        {!! Form::select('location_id', $business_locations, $location_id, [
                            'class' => 'form-control select2',
                            'style' => 'width:100%',
                            'placeholder' => __('messages.all'),
                        ]) !!}
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="form-group">
                        {!! Form::label('sku', 'SKU:') !!}
                        {!! Form::text('sku', $sku, ['class' => 'form-control', 'placeholder' => __('lang_v1.search')]) !!}
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="form-group">
                        {!! Form::label('variation_id', __('lang_v1.variation') . ' ID:') !!}
                        {!! Form::text('variation_id', $variation_id, ['class' => 'form-control']) !!}
                    </div>
                </div>
                <div class="col-md-3">
                    <div class="form-group">
                        <br>
                        <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white">@lang('report.apply_filters')</button>
                    </div>
                </div>
                {!! Form::close() !!}
            @endcomponent
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            @component('components.widget', ['class' => 'box-solid', 'title' => __('report.gap_class_legend_title')])
                <p class="text-muted" style="margin-bottom:10px;">{{ __('report.gap_class_legend_intro') }}</p>
                <dl class="dl-horizontal" style="margin-bottom:0;">
                    <dt><span class="label label-warning">@lang('report.gap_class_phantom')</span></dt>
                    <dd>@lang('report.gap_class_phantom_help')</dd>
                    <dt><span class="label label-info">@lang('report.gap_class_screen_high')</span></dt>
                    <dd>@lang('report.gap_class_screen_high_help')</dd>
                    <dt><span class="label label-info">@lang('report.gap_class_screen_low')</span></dt>
                    <dd>@lang('report.gap_class_screen_low_help')</dd>
                    <dt><span class="label label-danger">@lang('report.gap_class_poisoned_lots')</span></dt>
                    <dd>@lang('report.gap_class_poisoned_lots_help')</dd>
                </dl>
            @endcomponent
        </div>
    </div>

    <div class="row">
        <div class="col-md-12">
            @component('components.widget', ['class' => 'box-solid'])
                @if(($alignable_count ?? 0) > 0)
                    <div class="clearfix" style="margin-bottom:12px;">
                        {!! Form::open([
                            'url' => action([\App\Http\Controllers\StockLedgerGapsController::class, 'bulkAlign']),
                            'method' => 'post',
                            'style' => 'display:inline',
                        ]) !!}
                            @csrf
                            <input type="hidden" name="confirm" value="1">
                            @if(!empty($location_id))
                                <input type="hidden" name="location_id" value="{{ $location_id }}">
                            @endif
                            @if(!empty($variation_id))
                                <input type="hidden" name="variation_id" value="{{ $variation_id }}">
                            @endif
                            @if($sku !== '')
                                <input type="hidden" name="sku" value="{{ $sku }}">
                            @endif
                            <button type="submit" class="tw-dw-btn tw-dw-btn-primary tw-text-white"
                                onclick="return confirm(@json(__('report.stock_ledger_bulk_confirm', ['count' => $alignable_count])))">
                                @lang('report.stock_ledger_bulk_align')
                                ({{ $alignable_count }})
                            </button>
                        {!! Form::close() !!}
                        <span class="text-muted" style="margin-inline-start:8px;">
                            @lang('report.stock_ledger_bulk_help')
                            @if(($poisoned_count ?? 0) > 0)
                                — @lang('report.stock_ledger_bulk_skips_poisoned', ['count' => $poisoned_count])
                            @endif
                        </span>
                    </div>
                @endif
                <div class="table-responsive">
                    <table class="table table-bordered table-striped" id="stock_ledger_gaps_table">
                        <thead>
                            <tr>
                                <th></th>
                                <th>SKU</th>
                                <th>@lang('product.product_name')</th>
                                <th>@lang('purchase.business_location')</th>
                                <th>@lang('report.screen_stock')</th>
                                <th>@lang('report.sellable_lots')</th>
                                <th>@lang('report.gap')</th>
                                <th>@lang('report.gap_class')</th>
                                <th>@lang('report.last_audit')</th>
                                <th>@lang('messages.action')</th>
                            </tr>
                        </thead>
                        <tbody>
                        @forelse($gaps as $i => $row)
                            <tr>
                                <td>
                                    <button type="button" class="btn btn-xs btn-default gap-toggle" data-target="#gap-detail-{{ $i }}">
                                        <i class="fas fa-chevron-down"></i>
                                    </button>
                                </td>
                                <td>{{ $row->sku }}@if($row->sub_sku && $row->sub_sku !== $row->sku)<br><small>{{ $row->sub_sku }}</small>@endif</td>
                                <td>{{ $row->name }}</td>
                                <td>{{ $row->location_name }}</td>
                                <td><span class="display_currency" data-is_quantity="true">{{ $row->vld }}</span></td>
                                <td><span class="display_currency" data-is_quantity="true">{{ $row->sellable }}</span></td>
                                <td><span class="display_currency" data-is_quantity="true">{{ $row->gap }}</span></td>
                                <td>
                                    <span class="label label-{{ $row->gap_class === 'poisoned_lots' ? 'danger' : ($row->gap_class === 'phantom' ? 'warning' : 'info') }}">
                                        {{ __('report.gap_class_' . $row->gap_class) }}
                                    </span>
                                </td>
                                <td>
                                    @if($row->last_audit)
                                        <small>{{ $row->last_audit->source }}<br>{{ optional($row->last_audit->created_at)->toDateTimeString() }}</small>
                                    @else
                                        —
                                    @endif
                                </td>
                                <td>
                                    @if($row->gap_class === 'poisoned_lots')
                                        <button type="button" class="btn btn-xs btn-default" disabled title="@lang('report.stock_ledger_align_poisoned_blocked')">
                                            @lang('report.align_screen_stock')
                                        </button>
                                    @else
                                        {!! Form::open(['url' => action([\App\Http\Controllers\StockLedgerGapsController::class, 'align']), 'method' => 'post', 'style' => 'display:inline']) !!}
                                            @csrf
                                            <input type="hidden" name="variation_id" value="{{ $row->variation_id }}">
                                            <input type="hidden" name="location_id" value="{{ $row->location_id }}">
                                            <input type="hidden" name="confirm" value="1">
                                            <button type="submit" class="btn btn-xs btn-primary"
                                                onclick="return confirm(@json(__('report.align_screen_stock_confirm')))">
                                                @lang('report.align_screen_stock')
                                            </button>
                                        {!! Form::close() !!}
                                    @endif
                                </td>
                            </tr>
                            <tr id="gap-detail-{{ $i }}" class="gap-detail" style="display:none;">
                                <td colspan="10">
                                    <div class="well well-sm" style="margin:0;">
                                        <strong>@lang('report.gap_instructions')</strong>
                                        @include('report.partials.stock_ledger_gap_instructions', ['gap_class' => $row->gap_class, 'row' => $row])
                                        <p class="mb-0" style="margin-top:8px;">
                                            <a class="btn btn-xs btn-default" href="{{ $row->stock_history_url }}" target="_blank">@lang('lang_v1.product_stock_history')</a>
                                            <a class="btn btn-xs btn-default" href="{{ $row->purchase_create_url }}" target="_blank">@lang('purchase.add_purchase')</a>
                                            <a class="btn btn-xs btn-default" href="{{ $row->transfer_list_url }}" target="_blank">@lang('lang_v1.stock_transfers')</a>
                                        </p>
                                    </div>
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="10" class="text-center">@lang('report.stock_ledger_no_gaps')</td>
                            </tr>
                        @endforelse
                        </tbody>
                    </table>
                </div>
            @endcomponent
        </div>
    </div>
</section>

@endsection

@section('javascript')
<script>
$(function () {
    $(document).on('click', '.gap-toggle', function () {
        var target = $(this).data('target');
        $(target).toggle();
    });
    __currency_convert_recursively($('#stock_ledger_gaps_table'));
});
</script>
@endsection
