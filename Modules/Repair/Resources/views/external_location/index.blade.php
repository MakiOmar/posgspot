<a class="tw-dw-btn tw-dw-btn-primary tw-text-white tw-dw-btn-sm pull-right" data-href="{{action([\Modules\Repair\Http\Controllers\ExternalLocationController::class, 'create'])}}" id="add_external_location">
	<i class="fa fa-plus"></i>
	@lang('messages.add')
</a>
<br><br>
<p class="help-block">@lang('repair::lang.external_locations_help')</p>
<div class="table-responsive">
    <table class="table table-bordered table-striped" id="external_location_table" style="width: 100%">
        <thead>
            <tr>
                <th>@lang('messages.action')</th>
                <th>@lang('lang_v1.name')</th>
                <th>@lang('business.city')</th>
                <th>@lang('repair::lang.contact')</th>
                <th>@lang('sale.status')</th>
            </tr>
        </thead>
    </table>
</div>
<div class="modal fade" id="external_location_modal" tabindex="-1" role="dialog" aria-labelledby="myModalLabel"></div>
