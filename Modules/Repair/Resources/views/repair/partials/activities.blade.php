<!-- /.box-header -->
<div class="box-body">
    <table class="table table-condensed bg-gray">
        <tr>
            <th>@lang('lang_v1.date')</th>
            <th>@lang('messages.action')</th>
            <th>@lang('lang_v1.by')</th>
            <th>@lang('brand.note')</th>
        </tr>
        @forelse($activities as $activity)
            @if($activity->description != 'is_sent_notification')
                <tr>
                    <td>{{@format_datetime($activity->created_at)}}</td>
                    <td>
                        @if($activity->description == 'status_changed')
                            @lang('repair::lang.status_changed_to', ['status' => $activity->getExtraProperty('updated_status')])
                        @elseif(in_array($activity->description, ['device_transfer_started', 'device_transfer_received', 'device_transfer_cancelled'], true))
                            @lang('repair::lang.' . $activity->description)
                            @if(!empty($activity->getExtraProperty('from')) || !empty($activity->getExtraProperty('to')))
                                <br>
                                <small>
                                    @if(!empty($activity->getExtraProperty('from')))
                                        @lang('repair::lang.from'): {{ $activity->getExtraProperty('from') }}
                                    @endif
                                    @if(!empty($activity->getExtraProperty('to')))
                                        · @lang('repair::lang.to'): {{ $activity->getExtraProperty('to') }}
                                    @endif
                                </small>
                            @endif
                        @else
                            {{__('lang_v1.' . $activity->description)}}
                        @endif
                    </td>
                    <td>{{$activity->causer?->user_full_name ?? ''}}</td>
                    <td>
                        @if(!empty($activity->getExtraProperty('update_note')))
                            {{$activity->getExtraProperty('update_note')}}
                            <br>
                        @endif
                        @if(!empty($activity->getExtraProperty('external_confirmed_by')))
                            @lang('repair::lang.external_confirmed_by'): {{ $activity->getExtraProperty('external_confirmed_by') }}
                            <br>
                        @endif
                        @if(!empty($activity->getExtraProperty('updated_current_location')))
                            @lang('repair::lang.device_current_location'): {{ $activity->getExtraProperty('updated_current_location') }}
                            <br>
                        @endif
                        @if(!empty($activity->getExtraProperty('completed_on_from')))
                            @lang('repair::lang.completed_on_changed')
                            @lang('account.from'): {{@format_datetime($activity->getExtraProperty('completed_on_from'))}}
                            @lang('account.to'): {{@format_datetime($activity->getExtraProperty('completed_on_to'))}}
                        @endif
                    </td>
                </tr>
            @endif
        @empty
            <tr>
              <td colspan="4" class="text-center">
                @lang('purchase.no_records_found')
              </td>
            </tr>
        @endforelse
    </table>
</div>
<!-- /.box-body -->