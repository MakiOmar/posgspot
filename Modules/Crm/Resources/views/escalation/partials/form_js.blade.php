<script type="text/javascript">
    $(document).ready(function() {
        $('.datetimepicker').datetimepicker({
            format: moment_date_format + ' ' + moment_time_format,
            ignoreReadonly: true,
        });

        var userSearchUrl = '{{ action([\Modules\Crm\Http\Controllers\EscalationController::class, "searchUsers"]) }}';
        var invoiceSearchUrl = '{{ action([\Modules\Crm\Http\Controllers\EscalationController::class, "searchInvoices"]) }}';

        function initUserSelect(selector, allowClear) {
            var $el = $(selector);
            if ($el.length === 0) {
                return;
            }

            $el.select2({
                ajax: {
                    url: userSearchUrl,
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return { q: params.term || '' };
                    },
                    processResults: function(data) {
                        return { results: data || [] };
                    },
                },
                minimumInputLength: 1,
                allowClear: allowClear || false,
                width: '100%',
                placeholder: '{{ __("messages.please_select") }}',
            });
        }

        initUserSelect('#escalation_employee_id');
        initUserSelect('#escalation_observer_id', true);
        initUserSelect('#escalation_auditor_id', true);

        // Static dropdowns only (avoid double-init on AJAX selects)
        $('#source_id, #location_id, #escalation_category').select2({
            width: '100%',
            placeholder: '{{ __("messages.please_select") }}',
        });

        var customerSearchUrl = '/contacts/customers';
        var supplierSearchUrl = '{{ action([\Modules\Crm\Http\Controllers\EscalationController::class, "searchSuppliers"]) }}';
        var customerLabel = @json(__('contact.customer'));
        var supplierLabel = @json(__('crm::lang.escalation_trader'));
        var invoiceLabel = @json(__('crm::lang.escalation_invoice'));
        var purchaseLabel = @json(__('crm::lang.escalation_purchase_ref'));

        function isAccountingCategory() {
            return $('#escalation_category').val() === 'accounting';
        }

        function destroySelect2IfReady($el) {
            if ($el.hasClass('select2-hidden-accessible')) {
                $el.select2('destroy');
            }
        }

        function applyCategoryFields(clearParty) {
            var accounting = isAccountingCategory();
            $('#escalation_contact_label').text((accounting ? supplierLabel : customerLabel) + ':*');
            $('#escalation_invoice_label').text((accounting ? purchaseLabel : invoiceLabel) + ':');
            destroySelect2IfReady($('#escalation_contact_id'));
            $('#escalation_contact_id').select2({
                ajax: {
                    url: accounting ? supplierSearchUrl : customerSearchUrl,
                    dataType: 'json',
                    delay: 250,
                    data: function(params) {
                        return { q: params.term || '' };
                    },
                    processResults: function(data) {
                        return { results: data || [] };
                    },
                },
                minimumInputLength: 1,
                width: '100%',
                placeholder: '{{ __("messages.please_select") }}',
                templateResult: function(data) {
                    if (!data.id) {
                        return data.text;
                    }
                    var markup = '';
                    if (data.supplier_business_name || data.business_name) {
                        markup += (data.supplier_business_name || data.business_name) + '<br>';
                    }
                    markup += data.text || '';
                    if (data.mobile) {
                        markup += '<br>' + (typeof LANG !== 'undefined' ? LANG.mobile : 'Mobile') + ': ' + data.mobile;
                    }
                    return markup;
                },
                escapeMarkup: function(markup) {
                    return markup;
                },
            });

            if (clearParty) {
                $('#escalation_contact_id').val(null).trigger('change');
                $('#escalation_phone').val('');
                $('#escalation_transaction_id').val(null).trigger('change');
            }
        }

        $('#escalation_contact_id').on('select2:select', function(e) {
            var data = e.params.data;
            if (data.mobile) {
                $('#escalation_phone').val(data.mobile);
            }
            $('#escalation_transaction_id').val(null).trigger('change');
        });

        destroySelect2IfReady($('#escalation_transaction_id'));
        $('#escalation_transaction_id').select2({
            ajax: {
                url: invoiceSearchUrl,
                dataType: 'json',
                delay: 250,
                data: function(params) {
                    return {
                        q: params.term || '',
                        contact_id: $('#escalation_contact_id').val() || '',
                        category: $('#escalation_category').val() || ''
                    };
                },
                processResults: function(data) {
                    return { results: data || [] };
                },
            },
            minimumInputLength: 1,
            allowClear: true,
            width: '100%',
            placeholder: '{{ __("crm::lang.escalation_invoice_search_placeholder") }}',
            language: {
                inputTooShort: function(args) {
                    return '{{ __("crm::lang.escalation_invoice_search_help") }}';
                },
            },
        });

        applyCategoryFields(false);
        $('#escalation_category').on('change', function() {
            applyCategoryFields(true);
        });
    });
</script>
