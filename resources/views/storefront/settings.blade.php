@extends('layouts.app')
@section('title', 'Storefront Settings')

@section('content')
{{-- Storefront settings — public shop configuration (tabbed for length) --}}
<section class="content-header">
    <h1>Storefront Settings</h1>
</section>

<section class="content">
    @if (session('status'))
        @php
            $statusOk = (session('status')['success'] ?? true) !== false;
        @endphp
        <div class="alert alert-{{ $statusOk ? 'success' : 'danger' }} alert-dismissible">
            <button type="button" class="close" data-dismiss="alert">&times;</button>
            {{ session('status')['msg'] ?? ($statusOk ? 'Saved.' : 'Something went wrong.') }}
        </div>
    @endif

    <div class="row" style="margin-bottom: 10px;">
        <div class="col-md-12 text-right">
            <a href="{{ action([\App\Http\Controllers\StorefrontSettingController::class, 'export']) }}" class="btn btn-default btn-sm">
                <i class="fa fa-download"></i> Export storefront
            </a>
            <button type="button" class="btn btn-default btn-sm" data-toggle="modal" data-target="#storefront_settings_import_modal">
                <i class="fa fa-upload"></i> Import storefront
            </button>
            @can('purchase.create')
                <button type="button" class="btn btn-danger btn-sm" data-toggle="modal" data-target="#storefront_zero_online_stock_modal">
                    <i class="fa fa-ban"></i> Zero Online stock
                </button>
            @endcan
        </div>
    </div>

    {{-- Import storefront ZIP/JSON (outside main form so nested forms are avoided) --}}
    <div class="modal fade" id="storefront_settings_import_modal" tabindex="-1" role="dialog" aria-labelledby="storefront_settings_import_label">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                {!! Form::open(['url' => action([\App\Http\Controllers\StorefrontSettingController::class, 'import']), 'method' => 'post', 'files' => true, 'id' => 'storefront_settings_import_form']) !!}
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="storefront_settings_import_label">Import storefront</h4>
                </div>
                <div class="modal-body">
                    <p class="text-muted">
                        Upload a <strong>.zip</strong> exported from <strong>Export storefront</strong>
                        (settings, shipping zones, media files, media library, storefront coupons, category/brand overlays, translations).
                        Re-export from the source site after this update so the ZIP includes the full media library folder.
                        Legacy settings-only <strong>.json</strong> files are still accepted (no media files).
                        Secrets are never included in exports; blank secrets leave current values unchanged.
                        Orders, wishlist, and reviews are not imported.
                        Catalog overlays and translations apply only when matching product/category/brand slugs or SKUs already exist.
                    </p>
                    <div class="form-group">
                        {!! Form::label('import_file', 'Storefront export file (.zip or .json)') !!}
                        {!! Form::file('import_file', ['class' => 'form-control', 'accept' => '.zip,.json,application/zip,application/json', 'required' => true]) !!}
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">Import</button>
                </div>
                {!! Form::close() !!}
            </div>
        </div>
    </div>

    {{-- Zero Online stock (outside main form so nested forms are avoided) --}}
    @can('purchase.create')
    <div class="modal fade" id="storefront_zero_online_stock_modal" tabindex="-1" role="dialog" aria-labelledby="storefront_zero_online_stock_label">
        <div class="modal-dialog" role="document">
            <div class="modal-content">
                {!! Form::open(['url' => route('storefront.settings.zero-online-stock'), 'method' => 'post', 'id' => 'storefront_zero_online_stock_form']) !!}
                <div class="modal-header">
                    <button type="button" class="close" data-dismiss="modal" aria-label="Close"><span aria-hidden="true">&times;</span></button>
                    <h4 class="modal-title" id="storefront_zero_online_stock_label">Zero Online stock</h4>
                </div>
                <div class="modal-body">
                    <p>
                        This sets POS stock at the <strong>Online</strong> location to <strong>0</strong> for every product currently listed on the storefront.
                        Branch stock stays as it is. Listed products remain on the shop and show as out of stock when Online was their only selling qty.
                    </p>
                    <p class="text-muted">
                        The run writes stock adjustments, and first aligns screen qty to sellable lots when those two numbers differ.
                        Take a database backup before continuing. Undo is deleting those stock adjustments.
                    </p>
                    <div id="storefront_zero_online_stock_preview" class="well well-sm">Loading preview…</div>
                    <div class="checkbox">
                        <label>
                            {!! Form::checkbox('backup_confirmed', 1, false, ['id' => 'storefront_zero_online_stock_backup']) !!}
                            I have a current database backup
                        </label>
                    </div>
                    <div class="form-group">
                        {!! Form::label('confirm', 'Type ZERO ONLINE STOCK to confirm') !!}
                        {!! Form::text('confirm', null, ['class' => 'form-control', 'id' => 'storefront_zero_online_stock_confirm', 'autocomplete' => 'off']) !!}
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-danger" id="storefront_zero_online_stock_submit" disabled>Zero Online stock</button>
                </div>
                {!! Form::close() !!}
            </div>
        </div>
    </div>
    @endcan

    {!! Form::open(['url' => action([\App\Http\Controllers\StorefrontSettingController::class, 'update']), 'method' => 'post', 'id' => 'storefront_settings_form', 'files' => true]) !!}

    <div class="nav-tabs-custom">
        <ul class="nav nav-tabs" id="storefront_settings_tabs">
            <li class="active">
                <a href="#tab_general" data-toggle="tab" aria-expanded="true">
                    <i class="fa fa-cog"></i> General
                </a>
            </li>
            <li>
                <a href="#tab_appearance" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-paint-brush"></i> Appearance
                </a>
            </li>
            <li>
                <a href="#tab_shop_menu" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-th-list"></i> Shop menu
                </a>
            </li>
            <li>
                <a href="#tab_homepage" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-home"></i> Homepage
                </a>
            </li>
            <li>
                <a href="#tab_banners" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-picture-o"></i> Banners
                </a>
            </li>
            <li>
                <a href="#tab_contact" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-phone"></i> Contact &amp; social
                </a>
            </li>
            <li>
                <a href="#tab_footer" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-list"></i> Footer
                </a>
            </li>
            <li>
                <a href="#tab_about_team" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-users"></i> About team
                </a>
            </li>
            <li>
                <a href="#tab_checkout" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-shopping-cart"></i> Checkout
                </a>
            </li>
            <li>
                <a href="#tab_website_orders" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-globe"></i> @lang('lang_v1.website_orders')
                </a>
            </li>
            <li>
                <a href="#tab_payments" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-credit-card"></i> Payments
                </a>
            </li>
            <li>
                <a href="#tab_newsletter" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-envelope"></i> Newsletter
                </a>
            </li>
            <li>
                <a href="#tab_security" data-toggle="tab" aria-expanded="false">
                    <i class="fa fa-shield"></i> Security
                </a>
            </li>
        </ul>

        <div class="tab-content">
            {{-- General: locations, COD, maintenance, shipping --}}
            <div class="tab-pane active" id="tab_general">
                <div class="alert alert-info">
                    Select which locations sell online. If none are selected, the storefront catalog will show no products.
                </div>

                <div class="form-group">
                    {!! Form::label('selling_location_ids', 'Selling locations *') !!}
                    {!! Form::select('selling_location_ids[]', $locations->pluck('name', 'id'), $settings['selling_location_ids'] ?? [], ['class' => 'form-control select2', 'multiple' => true, 'style' => 'width:100%']) !!}
                </div>

                @can('purchase.create')
                    <div class="alert alert-warning">
                        To mark every listed product out of stock online, use <strong>Zero Online stock</strong> at the top of this page.
                        That writes Online-location qty to 0 and leaves other branches unchanged.
                    </div>
                @endcan

                <div class="form-group">
                    {!! Form::label('default_fulfillment_location_id', 'Default fulfillment location') !!}
                    {!! Form::select('default_fulfillment_location_id', ['' => '— Select —'] + $locations->pluck('name', 'id')->all(), $settings['default_fulfillment_location_id'] ?? null, ['class' => 'form-control select2', 'style' => 'width:100%']) !!}
                </div>

                <div class="row">
                    <div class="col-md-4">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('cod_enabled', 1, $settings['cod_enabled'] ?? false) !!} Enable Cash on Delivery
                            </label>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('maintenance_mode', 1, $settings['maintenance_mode'] ?? false) !!} Maintenance mode
                            </label>
                        </div>
                    </div>
                </div>

                {{-- COD allowlist: customers who keep cash on delivery while it is switched off for everyone --}}
                @php
                    $codAllowedEmails = (array) ($settings['cod_allowed_emails'] ?? []);
                @endphp
                <div class="form-group">
                    {!! Form::label('cod_allowed_emails', __('lang_v1.storefront_cod_allowed_emails')) !!}
                    {!! Form::select('cod_allowed_emails[]', array_combine($codAllowedEmails, $codAllowedEmails), $codAllowedEmails, [
                        'id' => 'cod_allowed_emails',
                        'class' => 'form-control js-cod-allowed-emails',
                        'multiple' => true,
                        'style' => 'width:100%',
                        'data-url' => route('storefront.settings.cod-customer-emails'),
                        'data-placeholder' => __('lang_v1.storefront_cod_allowed_emails_placeholder'),
                    ]) !!}
                    <p class="help-block">@lang('lang_v1.storefront_cod_allowed_emails_help')</p>
                </div>

                <hr>
                <h4>Shipping zones</h4>
                <p class="help-block">
                    Checkout matches the customer’s <strong>country + governorate</strong> (not city) to the first zone by priority.
                    Example: create “Greater Cairo” with selected governorates (Cairo, Giza, …) at priority 10,
                    then keep “Egypt” (whole country, no governorates) or “Everywhere else” for the rest.
                    Leave governorates empty on a country zone to cover the whole country.
                </p>
                <div class="checkbox" style="margin-bottom: 1rem;">
                    <label>
                        {!! Form::checkbox('shipping_hide_rates_until_address', 1, $settings['shipping']['hide_rates_until_address'] ?? true) !!}
                        Hide delivery rates until country and governorate are entered at checkout
                    </label>
                </div>
                <div id="storefront_shipping_zones_app">
                    <p class="text-muted">Loading zones…</p>
                </div>
                <div class="btn-group" style="margin-top: 0.75rem;">
                    <button type="button" class="btn btn-default btn-sm" id="sf_shipping_reload_zones">Reload zones</button>
                    <button type="button" class="btn btn-primary btn-sm" id="sf_shipping_add_zone">Add zone</button>
                </div>

                {{-- Edit zone modal --}}
                <div class="modal fade" id="sf_zone_modal" tabindex="-1" role="dialog">
                    <div class="modal-dialog" role="document">
                        <div class="modal-content">
                            <div class="modal-header">
                                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                                <h4 class="modal-title" id="sf_zone_modal_title">Edit zone</h4>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" id="sf_zone_id" value="">
                                <div class="form-group">
                                    <label for="sf_zone_name">Name</label>
                                    <input type="text" class="form-control" id="sf_zone_name" maxlength="191">
                                </div>
                                <div class="row">
                                    <div class="col-sm-4">
                                        <div class="form-group">
                                            <label for="sf_zone_priority">Priority (lower = first match)</label>
                                            <input type="number" class="form-control" id="sf_zone_priority" min="0" value="50">
                                        </div>
                                    </div>
                                    <div class="col-sm-4">
                                        <div class="checkbox" style="margin-top: 28px;">
                                            <label><input type="checkbox" id="sf_zone_enabled" checked> Enabled</label>
                                        </div>
                                    </div>
                                    <div class="col-sm-4">
                                        <div class="checkbox" style="margin-top: 28px;">
                                            <label><input type="checkbox" id="sf_zone_catch_all"> Catch-all (rest of world)</label>
                                        </div>
                                    </div>
                                </div>
                                <div id="sf_zone_locations_wrap">
                                    <div class="form-group">
                                        <label for="sf_zone_country">Country</label>
                                        <input type="text" class="form-control" id="sf_zone_country" value="EG" maxlength="8" placeholder="EG">
                                    </div>
                                    <div class="form-group">
                                        <label for="sf_zone_states">Governorates (Egypt)</label>
                                        <select id="sf_zone_states" class="form-control select2" multiple style="width:100%;" data-placeholder="Search governorates…"></select>
                                        <p class="help-block">Search and multi-select. Empty = whole country. City-level matching is not used.</p>
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                <button type="button" class="btn btn-primary" id="sf_zone_save">Save zone</button>
                            </div>
                        </div>
                    </div>
                </div>

                {{-- Edit method modal --}}
                <div class="modal fade" id="sf_method_modal" tabindex="-1" role="dialog">
                    <div class="modal-dialog" role="document">
                        <div class="modal-content">
                            <div class="modal-header">
                                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
                                <h4 class="modal-title" id="sf_method_modal_title">Edit method</h4>
                            </div>
                            <div class="modal-body">
                                <input type="hidden" id="sf_method_id" value="">
                                <input type="hidden" id="sf_method_zone_id" value="">
                                <div class="form-group" id="sf_method_type_wrap">
                                    <label for="sf_method_type">Type</label>
                                    <select id="sf_method_type" class="form-control">
                                        <option value="flat_rate">Flat rate</option>
                                        <option value="free_shipping">Free shipping</option>
                                        <option value="local_pickup">Local pickup</option>
                                    </select>
                                </div>
                                <div class="form-group">
                                    <label for="sf_method_title_en">Title (EN)</label>
                                    <input type="text" class="form-control" id="sf_method_title_en" maxlength="191">
                                </div>
                                <div class="form-group">
                                    <label for="sf_method_title_ar">Title (AR)</label>
                                    <input type="text" class="form-control" id="sf_method_title_ar" maxlength="191" dir="rtl">
                                </div>
                                <div class="checkbox">
                                    <label><input type="checkbox" id="sf_method_enabled" checked> Enabled</label>
                                </div>
                                <div id="sf_method_flat_fields">
                                    <div class="row">
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                <label for="sf_method_cost">Cost</label>
                                                <input type="number" step="0.01" min="0" class="form-control" id="sf_method_cost" value="0">
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                <label for="sf_method_eta_min">ETA min days</label>
                                                <input type="number" min="0" class="form-control" id="sf_method_eta_min" value="2">
                                            </div>
                                        </div>
                                        <div class="col-sm-4">
                                            <div class="form-group">
                                                <label for="sf_method_eta_max">ETA max days</label>
                                                <input type="number" min="0" class="form-control" id="sf_method_eta_max" value="5">
                                            </div>
                                        </div>
                                    </div>
                                    <div class="form-group">
                                        <label for="sf_method_per_kg">Extra per kg (optional)</label>
                                        <input type="number" step="0.01" min="0" class="form-control" id="sf_method_per_kg" value="0">
                                    </div>
                                </div>
                                <div id="sf_method_free_fields" style="display:none;">
                                    <div class="form-group">
                                        <label for="sf_method_min_amount">Min order amount for free shipping</label>
                                        <input type="number" step="0.01" min="0" class="form-control" id="sf_method_min_amount" value="1500">
                                    </div>
                                </div>
                                <div id="sf_method_pickup_fields" style="display:none;">
                                    <p class="help-block">Pickup uses locations with “Enable pickup”. Leave empty to allow all pickup-enabled branches.</p>
                                    <div class="form-group">
                                        <label for="sf_method_pickup_locations">Pickup locations (optional)</label>
                                        <select id="sf_method_pickup_locations" class="form-control select2" multiple style="width:100%;" data-placeholder="Search locations…"></select>
                                    </div>
                                    <div class="form-group">
                                        <label for="sf_method_pickup_cost">Pickup fee</label>
                                        <input type="number" step="0.01" min="0" class="form-control" id="sf_method_pickup_cost" value="0">
                                    </div>
                                </div>
                            </div>
                            <div class="modal-footer">
                                <button type="button" class="btn btn-default" data-dismiss="modal">Cancel</button>
                                <button type="button" class="btn btn-primary" id="sf_method_save">Save method</button>
                            </div>
                        </div>
                    </div>
                </div>

                <h5 style="margin-top: 1.5rem;">Shipping classes</h5>
                <p class="help-block">Assign classes on products; optional per-class costs on flat-rate methods (<code>class_costs</code>). Untick <strong>Requires shipping</strong> for classes such as "No shipping": those products skip shipping rates and the delivery address at checkout (a cart of only such items checks out with free "No shipping required").</p>
                <div id="storefront_shipping_classes_app"><p class="text-muted">Loading…</p></div>
                <button type="button" class="btn btn-default btn-sm" id="sf_shipping_add_class">Add shipping class</button>

                <hr>
                <h4>Couriers (optional)</h4>
                <div class="row">
                    <div class="col-md-4">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('courier_bosta_enabled', 1, $settings['couriers']['bosta']['enabled'] ?? false) !!} Enable Bosta
                            </label>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('courier_bosta_api_key', 'Bosta API key') !!}
                            {!! Form::password('courier_bosta_api_key', ['class' => 'form-control', 'placeholder' => !empty($settings['couriers']['bosta']['api_key']) ? '••••••••' : '', 'autocomplete' => 'new-password']) !!}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('courier_bosta_staging', 1, $settings['couriers']['bosta']['staging'] ?? false) !!} Bosta staging (optional; production is default)
                            </label>
                            <p class="help-block">Official WooCommerce plugin uses production only. Enable staging only when testing against Bosta’s staging API.</p>
                        </div>
                    </div>
                </div>

                <hr>
                <h4>Digital catalog (games accounts / gift cards)</h4>
                <p class="help-block">Maps Accounts catalog lines to POS products. Secrets allocate only after payment.</p>
                <div class="row">
                    <div class="col-md-4">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('digital_enabled', 1, $settings['digital']['enabled'] ?? true) !!} Enable digital catalog
                            </label>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('digital_accounts_store_profile_id', 'Accounts store profile ID') !!}
                            {!! Form::number('digital_accounts_store_profile_id', $settings['digital']['accounts_store_profile_id'] ?? 17, ['class' => 'form-control', 'min' => 1]) !!}
                        </div>
                    </div>
                </div>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('digital_primary_product_id', 'Primary account POS product ID') !!}
                            {!! Form::number('digital_primary_product_id', $settings['digital']['primary_product_id'] ?? null, ['class' => 'form-control', 'min' => 1]) !!}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('digital_secondary_product_id', 'Secondary account POS product ID') !!}
                            {!! Form::number('digital_secondary_product_id', $settings['digital']['secondary_product_id'] ?? null, ['class' => 'form-control', 'min' => 1]) !!}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('digital_gift_card_product_id', 'Gift card POS product ID') !!}
                            {!! Form::number('digital_gift_card_product_id', $settings['digital']['gift_card_product_id'] ?? null, ['class' => 'form-control', 'min' => 1]) !!}
                        </div>
                    </div>
                </div>

                {{-- Comment: POS document type — sell vs quotation for website checkout --}}
                <h4 style="margin-top: 20px;">Storefront → POS document</h4>
                <p class="help-block">
                    How website checkout creates a POS transaction. <strong>Final sell</strong> decreases stock immediately.
                    <strong>Quotation</strong> creates a draft quotation (same as Accounts send-to-POS) — stock is not decreased until staff converts it to a sale.
                </p>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('digital_pos_document_type', 'POS document type') !!}
                            {!! Form::select(
                                'digital_pos_document_type',
                                ['sell' => 'Final sell (current / default)', 'quotation' => 'Quotation (draft)'],
                                $settings['digital']['pos_document_type'] ?? 'sell',
                                ['class' => 'form-control']
                            ) !!}
                        </div>
                    </div>
                </div>

                {{-- Comment: when off, secrets stay on staff_note only --}}
                <h4 style="margin-top: 10px;">Digital credentials visibility</h4>
                <p class="help-block">
                    When unchecked, allocated account/card secrets stay on the POS <strong>Staff note</strong> only.
                    They are not written to sale line notes (invoice print), not returned in the account API, and not emailed to the customer.
                </p>
                <div class="row">
                    <div class="col-md-8">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox(
                                    'digital_expose_credentials_to_customer',
                                    1,
                                    array_key_exists('expose_credentials_to_customer', $settings['digital'] ?? [])
                                        ? ! empty($settings['digital']['expose_credentials_to_customer'])
                                        : true
                                ) !!}
                                Expose digital credentials to customer (account page, email, invoice sale description)
                            </label>
                        </div>
                    </div>
                </div>

                {{-- Digital PDP: WhatsApp ask + FAQ accordion (web + mobile) --}}
                <h4 style="margin-top: 20px;">Digital product page (PDP)</h4>
                <p class="help-block">
                    Shown on the digital game detail page (website and mobile app). WhatsApp falls back to Contact → WhatsApp when empty.
                    FAQ answers are plain text only (max 20 rows).
                </p>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('digital_ask_whatsapp', 'Ask about product — WhatsApp number') !!}
                            {!! Form::text(
                                'digital_ask_whatsapp',
                                $settings['digital']['ask_whatsapp'] ?? '',
                                ['class' => 'form-control', 'placeholder' => '2010xxxxxxx', 'maxlength' => 32]
                            ) !!}
                            <p class="help-block">Digits only (country code + number). Invalid values are cleared on save.</p>
                        </div>
                    </div>
                </div>
                @php
                    $digitalPdpFaqs = $settings['digital']['pdp_faqs'] ?? [];
                    if (! is_array($digitalPdpFaqs) || $digitalPdpFaqs === []) {
                        $digitalPdpFaqs = app(\App\Services\Storefront\StorefrontSettingService::class)->defaultDigitalPdpFaqs();
                    }
                @endphp
                <div id="digital_pdp_faqs_rows">
                    @foreach ($digitalPdpFaqs as $fi => $faq)
                        @php
                            $q = is_array($faq['question'] ?? null) ? $faq['question'] : ['en' => '', 'ar' => ''];
                            $a = is_array($faq['answer'] ?? null) ? $faq['answer'] : ['en' => '', 'ar' => ''];
                        @endphp
                        <div class="panel panel-default digital-pdp-faq-row" data-index="{{ $fi }}">
                            <div class="panel-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Question (EN)</label>
                                            <input type="text" class="form-control" name="digital_pdp_faqs[{{ $fi }}][question_en]" value="{{ $q['en'] ?? '' }}" maxlength="200">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Question (AR)</label>
                                            <input type="text" class="form-control" name="digital_pdp_faqs[{{ $fi }}][question_ar]" value="{{ $q['ar'] ?? '' }}" maxlength="200" dir="rtl">
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Answer (EN)</label>
                                            <textarea class="form-control" name="digital_pdp_faqs[{{ $fi }}][answer_en]" rows="3" maxlength="2000">{{ $a['en'] ?? '' }}</textarea>
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Answer (AR)</label>
                                            <textarea class="form-control" name="digital_pdp_faqs[{{ $fi }}][answer_ar]" rows="3" maxlength="2000" dir="rtl">{{ $a['ar'] ?? '' }}</textarea>
                                        </div>
                                    </div>
                                </div>
                                <button type="button" class="btn btn-danger btn-xs remove-digital-pdp-faq">Remove</button>
                            </div>
                        </div>
                    @endforeach
                </div>
                <button type="button" class="btn btn-default btn-sm" id="add_digital_pdp_faq_row">
                    <i class="fa fa-plus"></i> Add FAQ
                </button>
            </div>

            {{-- Appearance: theme, sale badge, catalog cards, announcement --}}
            <div class="tab-pane" id="tab_appearance">
                <h4>Theme</h4>
                {{-- Storefront accent color: drives the Qwik --gs-accent CSS variable --}}
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('theme_accent_color', 'Accent color') !!}
                            <div class="input-group">
                                {!! Form::text('theme_accent_color', $settings['theme']['accent_color'] ?? '#00d4aa', ['class' => 'form-control', 'id' => 'theme_accent_color', 'placeholder' => '#00d4aa', 'maxlength' => 7]) !!}
                                <span class="input-group-addon" style="padding:0;">
                                    {{-- Native color picker mirrors the text field --}}
                                    <input type="color" id="theme_accent_color_picker" value="{{ $settings['theme']['accent_color'] ?? '#00d4aa' }}" style="border:0;width:38px;height:34px;cursor:pointer;background:transparent;">
                                </span>
                            </div>
                            <p class="help-block">Primary highlight color used across the public storefront (buttons, links, badges).</p>
                        </div>
                    </div>
                </div>

                <hr>
                <h4>Storefront logo</h4>
                @php
                    $sfLogo = $settings['logo'] ?? ['image' => null, 'url' => ''];
                    $sfLogoImage = is_array($sfLogo) ? trim((string) ($sfLogo['image'] ?? '')) : '';
                    $sfLogoUrl = is_array($sfLogo) ? trim((string) ($sfLogo['url'] ?? '')) : '';
                    $sfLogoPreview = $sfLogoImage !== ''
                        ? asset('uploads/storefront_logo/'.$sfLogoImage)
                        : ($sfLogoUrl !== '' ? $sfLogoUrl : null);
                @endphp
                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            <label>Preview (desktop)</label>
                            <div style="width:120px;height:48px;border:1px solid #ddd;border-radius:4px;display:flex;align-items:center;justify-content:center;background:#fafafa;padding:4px;">
                                @if ($sfLogoPreview)
                                    <img src="{{ $sfLogoPreview }}" alt="" style="max-width:112px;max-height:40px;object-fit:contain;">
                                @else
                                    <span class="text-muted" style="font-size:11px;">POS business logo</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="form-group">
                            {!! Form::label('logo_image', 'Upload logo') !!}
                            {!! Form::file('logo_image', ['class' => 'form-control', 'accept' => 'image/png,image/jpeg,image/webp,image/svg+xml']) !!}
                            <input type="hidden" name="logo_existing_image" value="{{ $sfLogoImage }}">
                            <p class="help-block">PNG, SVG, WebP, or JPEG. Transparent PNG recommended for the dark header. Used on viewports wider than 1023px.</p>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('logo_url', 'Or external URL') !!}
                            {!! Form::text('logo_url', $sfLogoUrl, ['class' => 'form-control', 'maxlength' => 500, 'placeholder' => 'https://…/logo.png']) !!}
                            <p class="help-block">Used only when no uploaded file is set. Leave empty to use the POS business logo.</p>
                        </div>
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('logo_clear', 1, false) !!} Clear storefront logo (use POS business logo)
                            </label>
                        </div>
                    </div>
                </div>

                <h4 style="margin-top:18px;">Mobile logo <small class="text-muted">(optional)</small></h4>
                @php
                    $sfLogoMobile = $settings['logo_mobile'] ?? ['image' => null, 'url' => ''];
                    $sfLogoMobileImage = is_array($sfLogoMobile) ? trim((string) ($sfLogoMobile['image'] ?? '')) : '';
                    $sfLogoMobileUrl = is_array($sfLogoMobile) ? trim((string) ($sfLogoMobile['url'] ?? '')) : '';
                    $sfLogoMobilePreview = $sfLogoMobileImage !== ''
                        ? asset('uploads/storefront_logo/'.$sfLogoMobileImage)
                        : ($sfLogoMobileUrl !== '' ? $sfLogoMobileUrl : null);
                @endphp
                <p class="help-block" style="margin-top:0;">Shown in the header on viewports ≤1023px (phones/tablets). Leave empty to reuse the desktop storefront logo.</p>
                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            <label>Preview (mobile)</label>
                            <div style="width:120px;height:48px;border:1px solid #ddd;border-radius:4px;display:flex;align-items:center;justify-content:center;background:#fafafa;padding:4px;">
                                @if ($sfLogoMobilePreview)
                                    <img src="{{ $sfLogoMobilePreview }}" alt="" style="max-width:112px;max-height:40px;object-fit:contain;">
                                @elseif ($sfLogoPreview)
                                    <img src="{{ $sfLogoPreview }}" alt="" title="Falls back to desktop logo" style="max-width:112px;max-height:40px;object-fit:contain;opacity:0.55;">
                                @else
                                    <span class="text-muted" style="font-size:11px;">Same as desktop</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="form-group">
                            {!! Form::label('logo_mobile_image', 'Upload mobile logo') !!}
                            {!! Form::file('logo_mobile_image', ['class' => 'form-control', 'accept' => 'image/png,image/jpeg,image/webp,image/svg+xml']) !!}
                            <input type="hidden" name="logo_mobile_existing_image" value="{{ $sfLogoMobileImage }}">
                            <p class="help-block">Compact mark or stacked wordmark works best in the centered mobile header.</p>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('logo_mobile_url', 'Or external URL') !!}
                            {!! Form::text('logo_mobile_url', $sfLogoMobileUrl, ['class' => 'form-control', 'maxlength' => 500, 'placeholder' => 'https://…/logo-mobile.png']) !!}
                            <p class="help-block">Used only when no uploaded mobile file is set.</p>
                        </div>
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('logo_mobile_clear', 1, false) !!} Clear mobile logo (use desktop logo)
                            </label>
                        </div>
                    </div>
                </div>

                <hr>
                <h4>Favicon</h4>
                @php
                    $favicon = $settings['favicon'] ?? ['image' => null, 'url' => ''];
                    $faviconImage = is_array($favicon) ? trim((string) ($favicon['image'] ?? '')) : '';
                    $faviconUrl = is_array($favicon) ? trim((string) ($favicon['url'] ?? '')) : '';
                    $faviconPreview = $faviconImage !== ''
                        ? asset('uploads/storefront_favicon/'.$faviconImage)
                        : ($faviconUrl !== '' ? $faviconUrl : null);
                @endphp
                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            <label>Preview</label>
                            <div style="width:48px;height:48px;border:1px solid #ddd;border-radius:4px;display:flex;align-items:center;justify-content:center;background:#fafafa;">
                                @if ($faviconPreview)
                                    <img src="{{ $faviconPreview }}" alt="" style="max-width:40px;max-height:40px;object-fit:contain;">
                                @else
                                    <span class="text-muted" style="font-size:11px;">Default</span>
                                @endif
                            </div>
                        </div>
                    </div>
                    <div class="col-md-5">
                        <div class="form-group">
                            {!! Form::label('favicon_image', 'Upload favicon') !!}
                            {!! Form::file('favicon_image', ['class' => 'form-control', 'accept' => 'image/png,image/jpeg,image/webp,image/svg+xml,image/x-icon,.ico']) !!}
                            <input type="hidden" name="favicon_existing_image" value="{{ $faviconImage }}">
                            <p class="help-block">PNG, SVG, WebP, JPEG, or ICO. Square 32×32 or 48×48 works best.</p>
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('favicon_url', 'Or external URL') !!}
                            {!! Form::text('favicon_url', $faviconUrl, ['class' => 'form-control', 'maxlength' => 500, 'placeholder' => 'https://…/favicon.png']) !!}
                            <p class="help-block">Used only when no uploaded file is set.</p>
                        </div>
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('favicon_clear', 1, false) !!} Clear favicon (use storefront default)
                            </label>
                        </div>
                    </div>
                </div>

                <hr>
                <h4>Sale badge (product cards)</h4>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('sale_badge_mode', 'Badge style') !!}
                            {!! Form::select('sale_badge_mode', [
                                'percent' => 'Discount percent (e.g. -20%)',
                                'text' => 'Custom text',
                            ], $settings['sale_badge']['mode'] ?? 'percent', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('sale_badge_text_en', 'Badge text EN (when style is Custom text)') !!}
                            {!! Form::text('sale_badge_text_en', is_array($settings['sale_badge']['text'] ?? null) ? ($settings['sale_badge']['text']['en'] ?? 'Sale') : ($settings['sale_badge']['text'] ?? 'Sale'), ['class' => 'form-control', 'maxlength' => 30]) !!}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('sale_badge_text_ar', 'Badge text AR') !!}
                            {!! Form::text('sale_badge_text_ar', is_array($settings['sale_badge']['text'] ?? null) ? ($settings['sale_badge']['text']['ar'] ?? '') : '', ['class' => 'form-control', 'maxlength' => 30]) !!}
                        </div>
                    </div>
                </div>
                <p class="help-block">Shown on product cards when an online sale price is set on the product in POS (lower than the regular selling price).</p>

                <hr>
                <h4>Product listing cards</h4>
                <div class="checkbox">
                    <label>
                        {!! Form::checkbox('catalog_show_availability_on_cards', 1, $settings['catalog']['show_availability_on_cards'] ?? true) !!}
                        Show &ldquo;Check store availability&rdquo; on out-of-stock product cards
                    </label>
                </div>
                <p class="help-block">When enabled, out-of-stock items on the shop listing show a button to open the per-store stock modal (same as the product page).</p>

                <hr>
                <h4>Announcement bar</h4>
                <div class="checkbox">
                    <label>
                        {!! Form::checkbox('announcement_enabled', 1, $settings['announcement']['enabled'] ?? false) !!} Show announcement bar
                    </label>
                </div>
                <div class="form-group">
                    {!! Form::label('announcement_message_en', 'Message (English)') !!}
                    @php $annMsg = $settings['announcement']['message'] ?? ''; @endphp
                    {!! Form::text('announcement_message_en', is_array($annMsg) ? ($annMsg['en'] ?? '') : $annMsg, ['class' => 'form-control']) !!}
                </div>
                <div class="form-group">
                    {!! Form::label('announcement_message_ar', 'Message (Arabic)') !!}
                    {!! Form::text('announcement_message_ar', is_array($annMsg) ? ($annMsg['ar'] ?? '') : '', ['class' => 'form-control', 'dir' => 'rtl']) !!}
                </div>
                <div class="form-group">
                    {!! Form::label('announcement_link', 'Link (optional)') !!}
                    {!! Form::text('announcement_link', $settings['announcement']['link'] ?? '', ['class' => 'form-control']) !!}
                </div>
            </div>

            {{-- Shop mega Physical column: ordered categories + optional group headers --}}
            <div class="tab-pane" id="tab_shop_menu">
                @php
                    $shopMenuPhysical = app(\App\Services\Storefront\StorefrontSettingService::class)
                        ->normalizeShopMenu($settings['shop_menu'] ?? null)['physical'] ?? [];
                    $shopMenuCategories = collect($homepage_categories ?? [])->filter(function ($c) {
                        $hay = strtolower(trim(($c['slug'] ?? '').' '.($c['name'] ?? '')));
                        if (preg_match('/(digital[\s_-]*games?|gift[\s_-]*cards?|giftcards?)/i', $hay)) {
                            return false;
                        }
                        $name = trim((string) ($c['name'] ?? ''));
                        if (str_contains($name, 'ألعاب رقمية') || str_contains($name, 'بطاقات الهدايا')) {
                            return false;
                        }
                        return true;
                    })->values()->all();
                @endphp
                <div class="alert alert-info">
                    Build the <strong>Physical</strong> column of the Shop mega menu (web + mobile app).
                    Drag to reorder. Drag <strong>right</strong> to nest under the previous group; drag <strong>left</strong> to un-nest (or drop onto a group). Max 5 levels.
                    Leave empty to use the automatic category list.
                    Digital games / gift cards stay in the Digital column (not editable here).
                </div>
                <div class="row" id="storefront_shop_menu_builder">
                    <script type="application/json" id="sf-shop-menu-categories-json">{!! json_encode($shopMenuCategories, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) !!}</script>
                    <script type="application/json" id="sf-shop-menu-physical-json">{!! json_encode($shopMenuPhysical, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) !!}</script>
                    <div class="col-md-4">
                        <h4>Add category</h4>
                        <select id="sf_shop_menu_cat_select" class="form-control" style="margin-bottom:8px;">
                            <option value="">— Select category —</option>
                        </select>
                        <button type="button" class="btn btn-default btn-sm" id="sf_shop_menu_add_link">
                            <i class="fa fa-plus"></i> Add category link
                        </button>
                        <button type="button" class="btn btn-default btn-sm" id="sf_shop_menu_add_group">
                            <i class="fa fa-folder-o"></i> Add group
                        </button>
                        <p class="help-block" style="margin-top:12px;">
                            Drag to reorder. Drag <strong>right</strong> to nest under the previous group; drag <strong>left</strong> to un-nest.
                            You can also drop items onto a group (up to 5 levels).
                        </p>
                    </div>
                    <div class="col-md-8">
                        <h4>Physical menu tree</h4>
                        <ul id="sf_shop_menu_tree" class="sf-shop-menu-tree list-unstyled"></ul>
                        <p class="text-muted sf-shop-menu-empty" style="display:none;">No items — storefront will use the automatic Physical list.</p>
                    </div>
                </div>
                <input type="hidden" name="shop_menu_physical" id="shop_menu_physical" value="{{ e(json_encode($shopMenuPhysical, JSON_UNESCAPED_UNICODE)) }}">
            </div>

            {{-- Homepage section builder (Vue island). JSON bootstraps via script tags — not data-* attributes —
                 so large SVG trust-badge markup cannot break HTML attribute parsing. --}}
            <div class="tab-pane" id="tab_homepage">
                <div class="alert alert-warning" style="margin-bottom:12px;">
                    Use <strong>Save homepage</strong> on this tab to persist section changes.
                    The page-level <strong>Save settings</strong> button does not save the homepage builder.
                </div>
                <div
                    id="storefront-homepage-builder"
                    data-save-url="{{ action([\App\Http\Controllers\StorefrontSettingController::class, 'updateHomepageSections']) }}"
                    data-upload-url="{{ action([\App\Http\Controllers\StorefrontSettingController::class, 'uploadHomepageMedia']) }}"
                    data-search-url="{{ url('/api/storefront/v1/search') }}"
                    data-products-url="{{ url('/api/storefront/v1/products') }}"
                    data-media-url="{{ action([\App\Http\Controllers\StorefrontSettingController::class, 'listMedia']) }}"
                    data-media-delete-url="{{ url('/storefront/media') }}"
                >
                    <script type="application/json" id="sf-hp-sections-json">{!! json_encode($homepage_sections ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) !!}</script>
                    <script type="application/json" id="sf-hp-types-json">{!! json_encode($homepage_section_types ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) !!}</script>
                    <script type="application/json" id="sf-hp-categories-json">{!! json_encode($homepage_categories ?? [], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS) !!}</script>
                    <p class="text-muted">Loading homepage builder…</p>
                </div>
            </div>

            {{-- Promotional banners: homepage + category --}}
            <div class="tab-pane" id="tab_banners">
                <div class="alert alert-info">
                    Upload or link images for the storefront homepage and category pages. Category banners need a matching category slug.
                </div>
                @php $promoBanners = $settings['banners'] ?? []; @endphp
                <div class="table-responsive">
                    <table class="table table-bordered" id="banners_table">
                        <thead>
                            <tr>
                                <th style="width:12%">Placement</th>
                                <th style="width:12%">Category slug</th>
                                <th style="width:14%">Title EN / AR</th>
                                <th style="width:14%">Link</th>
                                <th style="width:14%">Image URL</th>
                                <th style="width:12%">Upload</th>
                                <th style="width:6%">Sort</th>
                                <th style="width:6%">On</th>
                                <th style="width:8%">Preview</th>
                                <th style="width:4%"></th>
                            </tr>
                        </thead>
                        <tbody id="banners_tbody">
                            @foreach ($promoBanners as $biIndex => $banner)
                                @php
                                    $bTitle = $banner['title'] ?? [];
                                    $bImage = $banner['image'] ?? null;
                                    $bUrl = $banner['url'] ?? '';
                                    $bPreview = ! empty($bImage)
                                        ? asset('uploads/storefront_banners/'.$bImage)
                                        : $bUrl;
                                @endphp
                                <tr class="banner-row" data-index="{{ $biIndex }}">
                                    <td>
                                        <input type="hidden" name="banners[{{ $biIndex }}][id]" value="{{ $banner['id'] ?? '' }}">
                                        <select class="form-control banner-placement" name="banners[{{ $biIndex }}][placement]">
                                            <option value="home" @if(($banner['placement'] ?? 'home') === 'home') selected @endif>Home</option>
                                            <option value="category" @if(($banner['placement'] ?? '') === 'category') selected @endif>Category</option>
                                        </select>
                                    </td>
                                    <td>
                                        <input type="text" class="form-control banner-category-slug" name="banners[{{ $biIndex }}][category_slug]" value="{{ $banner['category_slug'] ?? '' }}" maxlength="191" placeholder="e.g. playstation" @if(($banner['placement'] ?? 'home') !== 'category') disabled @endif>
                                    </td>
                                    <td>
                                        <input type="text" class="form-control" name="banners[{{ $biIndex }}][title_en]" value="{{ is_array($bTitle) ? ($bTitle['en'] ?? '') : '' }}" maxlength="120" placeholder="EN alt/title">
                                        <input type="text" class="form-control" name="banners[{{ $biIndex }}][title_ar]" value="{{ is_array($bTitle) ? ($bTitle['ar'] ?? '') : '' }}" maxlength="120" placeholder="AR" dir="rtl" style="margin-top:4px;">
                                    </td>
                                    <td>
                                        <input type="text" class="form-control" name="banners[{{ $biIndex }}][link]" value="{{ $banner['link'] ?? '' }}" maxlength="500" placeholder="/products or https://…">
                                    </td>
                                    <td>
                                        <input type="text" class="form-control" name="banners[{{ $biIndex }}][url]" value="{{ $bUrl }}" maxlength="500" placeholder="https://…">
                                        <input type="hidden" name="banners[{{ $biIndex }}][existing_image]" value="{{ $bImage }}">
                                    </td>
                                    <td>
                                        <input type="file" class="form-control" name="banner_image_{{ $biIndex }}" accept="image/*">
                                    </td>
                                    <td>
                                        <input type="number" class="form-control" name="banners[{{ $biIndex }}][sort_order]" value="{{ (int) ($banner['sort_order'] ?? $biIndex) }}" min="0" max="999">
                                    </td>
                                    <td class="text-center">
                                        <input type="checkbox" name="banners[{{ $biIndex }}][enabled]" value="1" @if(!empty($banner['enabled'])) checked @endif>
                                    </td>
                                    <td class="text-center">
                                        @if ($bPreview)
                                            <img src="{{ $bPreview }}" alt="" style="max-height:36px;max-width:72px;">
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-danger btn-xs remove-banner" title="Remove">&times;</button>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
                <button type="button" class="btn btn-default btn-sm" id="add_banner_row">
                    <i class="fa fa-plus"></i> Add banner
                </button>
                <p class="help-block">Max 12 banners. Prefer wide images (~1200×400). Relative links like <code>/products</code> work on the storefront.</p>
            </div>

            {{-- Contact & social --}}
            <div class="tab-pane" id="tab_contact">
                <h4>Contact</h4>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('contact_phone', 'Phone') !!}
                            {!! Form::text('contact_phone', $settings['contact']['phone'] ?? '', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('contact_email', 'Email') !!}
                            {!! Form::email('contact_email', $settings['contact']['email'] ?? '', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('contact_whatsapp', 'WhatsApp') !!}
                            {!! Form::text('contact_whatsapp', $settings['contact']['whatsapp'] ?? '', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                </div>

                <hr>
                {{-- Contact form inbox: SMTP username from business email settings, not a field on this page --}}
                <h4>@lang('lang_v1.storefront_notify_type_contact')</h4>
                <p class="help-block">@lang('lang_v1.storefront_contact_inbox_help')</p>
                @include('storefront.partials.test_email_button', ['type' => 'contact', 'input' => null])

                <hr>
                <h4>Sell to us (trade-in)</h4>
                <p class="help-block">Requires <code>STOREFRONT_SELL_TO_US=true</code>. Leave blank to use the contact form inbox.</p>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('sell_to_us_notify_email', 'Sell to us notify email') !!}
                            {!! Form::email('sell_to_us_notify_email', $settings['sell_to_us']['notify_email'] ?? '', ['class' => 'form-control', 'placeholder' => 'tradein@example.com']) !!}
                        </div>
                    </div>
                </div>
                @include('storefront.partials.test_email_button', ['type' => 'sell_to_us', 'input' => 'sell_to_us_notify_email'])

                <hr>
                <h4>Request a product</h4>
                <p class="help-block">Requires <code>STOREFRONT_REQUEST_PRODUCT=true</code>. Leave blank to use the contact form inbox.</p>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('request_product_notify_email', 'Request product notify email') !!}
                            {!! Form::email('request_product_notify_email', $settings['request_product']['notify_email'] ?? '', ['class' => 'form-control', 'placeholder' => 'requests@example.com']) !!}
                        </div>
                    </div>
                </div>
                @include('storefront.partials.test_email_button', ['type' => 'request_product', 'input' => 'request_product_notify_email'])

                <hr>
                <h4>Social links</h4>
                <div class="row">
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('social_facebook', 'Facebook URL') !!}
                            {!! Form::text('social_facebook', $settings['social']['facebook'] ?? '', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('social_instagram', 'Instagram URL') !!}
                            {!! Form::text('social_instagram', $settings['social']['instagram'] ?? '', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('social_tiktok', 'TikTok URL') !!}
                            {!! Form::text('social_tiktok', $settings['social']['tiktok'] ?? '', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                    <div class="col-md-3">
                        <div class="form-group">
                            {!! Form::label('social_youtube', 'YouTube URL') !!}
                            {!! Form::text('social_youtube', $settings['social']['youtube'] ?? '', ['class' => 'form-control']) !!}
                        </div>
                    </div>
                </div>
            </div>

            {{-- Footer: contact column title + editable link menus (FOOTER_MAX_COLUMNS) --}}
            <div class="tab-pane" id="tab_footer">
                @php
                    $footerMaxColumns = \App\Services\Storefront\StorefrontSettingService::FOOTER_MAX_COLUMNS;
                    $footerSettings = app(\App\Services\Storefront\StorefrontSettingService::class)
                        ->normalizeFooter($settings['footer'] ?? null);
                    $footerColumns = $footerSettings['columns'] ?? [];
                    while (count($footerColumns) < $footerMaxColumns) {
                        $footerColumns[] = [
                            'id' => 'col_'.(count($footerColumns) + 1),
                            'title' => ['en' => '', 'ar' => ''],
                            'links' => [],
                        ];
                    }
                    $footerColumns = array_slice($footerColumns, 0, $footerMaxColumns);
                @endphp
                <div class="alert alert-info">
                    The first storefront footer column is the <strong>brand</strong> (logo, slogan, social links from the Contact tab).
                    Configure up to <strong>{{ $footerMaxColumns }} link menus</strong> here; empty menus are hidden.
                    Paths like <code>/account</code> are locale-prefixed automatically, and a URL repeated in another menu is dropped on save.
                    Build Your Bundle and Sell to Us are added automatically when those modules are enabled.
                </div>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('footer_contact_title_en', 'Contact column title (EN)') !!}
                            {!! Form::text('footer_contact_title_en', $footerSettings['contact_title']['en'] ?? 'Contact Info', ['class' => 'form-control', 'maxlength' => 80]) !!}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('footer_contact_title_ar', 'Contact column title (AR)') !!}
                            {!! Form::text('footer_contact_title_ar', $footerSettings['contact_title']['ar'] ?? '', ['class' => 'form-control', 'maxlength' => 80, 'dir' => 'rtl']) !!}
                        </div>
                    </div>
                </div>
                <div id="footer_columns_app">
                    @foreach ($footerColumns as $ci => $col)
                        <div class="panel panel-default footer-column-panel" data-col-index="{{ $ci }}">
                            <div class="panel-heading">
                                <strong>Menu column {{ $ci + 1 }}</strong>
                                <input type="hidden" name="footer_columns[{{ $ci }}][id]" value="{{ $col['id'] ?? ('col_'.($ci+1)) }}">
                            </div>
                            <div class="panel-body">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Title (EN)</label>
                                            <input type="text" class="form-control" name="footer_columns[{{ $ci }}][title_en]" value="{{ $col['title']['en'] ?? '' }}" maxlength="80">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Title (AR)</label>
                                            <input type="text" class="form-control" name="footer_columns[{{ $ci }}][title_ar]" value="{{ $col['title']['ar'] ?? '' }}" maxlength="80" dir="rtl">
                                        </div>
                                    </div>
                                </div>
                                <table class="table table-condensed table-bordered footer-links-table">
                                    <thead>
                                        <tr>
                                            <th style="width:28%">Label (EN)</th>
                                            <th style="width:28%">Label (AR)</th>
                                            <th>URL / path</th>
                                            <th style="width:70px"></th>
                                        </tr>
                                    </thead>
                                    <tbody class="footer-links-tbody">
                                        @foreach (($col['links'] ?? []) as $li => $link)
                                            <tr class="footer-link-row">
                                                <td>
                                                    <input type="hidden" name="footer_columns[{{ $ci }}][links][{{ $li }}][id]" value="{{ $link['id'] ?? '' }}">
                                                    <input type="text" class="form-control input-sm" name="footer_columns[{{ $ci }}][links][{{ $li }}][label_en]" value="{{ $link['label']['en'] ?? '' }}" maxlength="80">
                                                </td>
                                                <td>
                                                    <input type="text" class="form-control input-sm" name="footer_columns[{{ $ci }}][links][{{ $li }}][label_ar]" value="{{ $link['label']['ar'] ?? '' }}" maxlength="80" dir="rtl">
                                                </td>
                                                <td>
                                                    <input type="text" class="form-control input-sm" name="footer_columns[{{ $ci }}][links][{{ $li }}][url]" value="{{ $link['url'] ?? '' }}" maxlength="500" placeholder="/products or https://…">
                                                </td>
                                                <td class="text-center">
                                                    <button type="button" class="btn btn-danger btn-xs remove-footer-link" title="Remove">&times;</button>
                                                </td>
                                            </tr>
                                        @endforeach
                                    </tbody>
                                </table>
                                <button type="button" class="btn btn-default btn-xs add-footer-link" data-col="{{ $ci }}">
                                    <i class="fa fa-plus"></i> Add link
                                </button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>

            {{-- About page team cards --}}
            <div class="tab-pane" id="tab_about_team">
                <h4>About us — team</h4>
                <p class="help-block">
                    Shown on the public About page as photo cards (name, role, optional social links).
                    Upload a portrait or paste an image URL. Max 12 people. Order follows this list.
                </p>
                @php
                    $aboutTeam = $settings['about_team'] ?? [];
                    if (! is_array($aboutTeam) || $aboutTeam === []) {
                        $aboutTeam = app(\App\Services\Storefront\StorefrontSettingService::class)->defaultAboutTeam();
                    }
                    $teamSocialKeys = ['facebook', 'instagram', 'x', 'youtube', 'tiktok', 'linkedin', 'behance'];
                @endphp
                <div id="about_team_rows">
                    @foreach ($aboutTeam as $ti => $member)
                        @php
                            $memberImage = $member['image'] ?? null;
                            $memberUrl = $member['url'] ?? '';
                            $memberPreview = ! empty($memberImage)
                                ? asset('uploads/storefront_about_team/'.$memberImage)
                                : $memberUrl;
                            $memberRole = $member['role'] ?? [];
                            $memberSocial = is_array($member['social'] ?? null) ? $member['social'] : [];
                        @endphp
                        <div class="panel panel-default about-team-row" data-index="{{ $ti }}">
                            <div class="panel-body">
                                <div class="row">
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label>Name</label>
                                            <input type="text" class="form-control" name="about_team[{{ $ti }}][name]" value="{{ $member['name'] ?? '' }}" maxlength="80">
                                            <input type="hidden" name="about_team[{{ $ti }}][existing_image]" value="{{ $memberImage }}">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label>Role (EN)</label>
                                            <input type="text" class="form-control" name="about_team[{{ $ti }}][role_en]" value="{{ is_array($memberRole) ? ($memberRole['en'] ?? '') : $memberRole }}" maxlength="80">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label>Role (AR)</label>
                                            <input type="text" class="form-control" name="about_team[{{ $ti }}][role_ar]" value="{{ is_array($memberRole) ? ($memberRole['ar'] ?? '') : '' }}" maxlength="80" dir="rtl">
                                        </div>
                                    </div>
                                </div>
                                <div class="row">
                                    <div class="col-md-5">
                                        <div class="form-group">
                                            <label>Image URL (optional)</label>
                                            <input type="text" class="form-control" name="about_team[{{ $ti }}][url]" value="{{ $memberUrl }}" maxlength="500" placeholder="https://…">
                                        </div>
                                    </div>
                                    <div class="col-md-4">
                                        <div class="form-group">
                                            <label>Upload photo</label>
                                            <input type="file" class="form-control" name="about_team_image_{{ $ti }}" accept="image/*">
                                        </div>
                                    </div>
                                    <div class="col-md-2 text-center">
                                        @if (! empty($memberPreview))
                                            <img src="{{ $memberPreview }}" alt="" style="max-height: 72px; max-width: 100%; object-fit: cover;">
                                        @else
                                            <span class="text-muted">No photo</span>
                                        @endif
                                    </div>
                                    <div class="col-md-1 text-right">
                                        <button type="button" class="btn btn-danger btn-xs remove-about-team" title="Remove">&times;</button>
                                    </div>
                                </div>
                                <div class="row">
                                    @foreach ($teamSocialKeys as $socialKey)
                                        <div class="col-md-3">
                                            <div class="form-group">
                                                <label>{{ ucfirst($socialKey) }}</label>
                                                <input type="text" class="form-control input-sm" name="about_team[{{ $ti }}][{{ $socialKey }}]" value="{{ $memberSocial[$socialKey] ?? '' }}" maxlength="500" placeholder="https://…">
                                            </div>
                                        </div>
                                    @endforeach
                                </div>
                            </div>
                        </div>
                    @endforeach
                </div>
                <button type="button" class="btn btn-default btn-sm" id="add_about_team_row">
                    <i class="fa fa-plus"></i> Add team member
                </button>
            </div>

            {{-- Checkout: promo codes, reward points --}}
            <div class="tab-pane" id="tab_checkout">
                <h4 id="promo-checkout-settings">Promo codes (storefront checkout)</h4>
                @php $promoCodes = $settings['promo_codes'] ?? []; @endphp
                <div class="row">
                    <div class="col-md-6">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('promo_codes_enabled_at_checkout', 1, $promoCodes['enabled_at_checkout'] ?? true) !!}
                                Show promo code field at cart/checkout (signed-in customers)
                            </label>
                        </div>
                        <p class="help-block">When off, customers cannot apply promo codes online even if codes exist in POS.</p>
                    </div>
                    <div class="col-md-6">
                        <div class="checkbox">
                            <label>
                                {!! Form::checkbox('promo_codes_allow_stacking', 1, $promoCodes['allow_stacking'] ?? false) !!}
                                Allow multiple promo codes per order
                            </label>
                        </div>
                        <p class="help-block">When off, only one promo code can be applied per checkout.</p>
                    </div>
                </div>

                <hr>
                <h4>Reward points (storefront label)</h4>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('reward_points_name_en', 'Name (English)') !!}
                            @php $rpName = $settings['reward_points']['name'] ?? ['en' => 'Reward Points', 'ar' => '']; @endphp
                            {!! Form::text('reward_points_name_en', is_array($rpName) ? ($rpName['en'] ?? '') : $rpName, ['class' => 'form-control']) !!}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('reward_points_name_ar', 'Name (Arabic)') !!}
                            {!! Form::text('reward_points_name_ar', is_array($rpName) ? ($rpName['ar'] ?? '') : '', ['class' => 'form-control', 'dir' => 'rtl']) !!}
                        </div>
                    </div>
                </div>
            </div>

            {{-- Website orders: staff notify inbox + unpaid online cleanup --}}
            <div class="tab-pane" id="tab_website_orders">
                <h4>@lang('lang_v1.website_orders')</h4>
                <p class="help-block">@lang('lang_v1.orders_notify_email_help')</p>
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('orders_notify_email', __('lang_v1.orders_notify_email')) !!}
                            {!! Form::email('orders_notify_email', $settings['orders']['notify_email'] ?? '', ['class' => 'form-control', 'placeholder' => 'orders@example.com']) !!}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('orders_unpaid_abandon_after_hours', __('lang_v1.orders_unpaid_abandon_after_hours')) !!}
                            {!! Form::number('orders_unpaid_abandon_after_hours', $settings['orders']['unpaid_abandon_after_hours'] ?? 24, ['class' => 'form-control', 'min' => 0, 'max' => 720, 'step' => 1]) !!}
                            <p class="help-block">@lang('lang_v1.orders_unpaid_abandon_after_hours_help')</p>
                        </div>
                    </div>
                </div>
                @include('storefront.partials.test_email_button', ['type' => 'orders', 'input' => 'orders_notify_email'])
            </div>

            {{-- Payments: footer icons + gateway --}}
            <div class="tab-pane" id="tab_payments">
                <h4 id="payment-icons-settings">Footer payment icons</h4>
                <p class="help-block">
                    Icons shown in the storefront footer (informational only — not checkout methods).
                    Upload an image or paste an external image URL. Max 20 icons.
                </p>
                @php
                    $paymentIcons = $settings['payment_icons'] ?? [];
                    if (! is_array($paymentIcons)) {
                        $paymentIcons = [];
                    }
                @endphp
                <div class="table-responsive">
                    <table class="table table-bordered" id="payment_icons_table">
                        <thead>
                            <tr>
                                <th style="width: 22%;">Label (alt text)</th>
                                <th style="width: 28%;">Image URL (optional)</th>
                                <th style="width: 28%;">Upload image</th>
                                <th style="width: 14%;">Preview</th>
                                <th style="width: 8%;"></th>
                            </tr>
                        </thead>
                        <tbody id="payment_icons_tbody">
                            @forelse ($paymentIcons as $piIndex => $pi)
                                @php
                                    $piLabel = $pi['label'] ?? '';
                                    $piImage = $pi['image'] ?? null;
                                    $piUrl = $pi['url'] ?? '';
                                    $piPreview = ! empty($piImage)
                                        ? asset('uploads/storefront_payment_icons/'.$piImage)
                                        : $piUrl;
                                @endphp
                                <tr class="payment-icon-row" data-index="{{ $piIndex }}">
                                    <td>
                                        <input type="text" class="form-control" name="payment_icons[{{ $piIndex }}][label]" value="{{ $piLabel }}" maxlength="80" placeholder="e.g. Visa">
                                        <input type="hidden" name="payment_icons[{{ $piIndex }}][existing_image]" value="{{ $piImage }}">
                                    </td>
                                    <td>
                                        <input type="text" class="form-control payment-icon-url" name="payment_icons[{{ $piIndex }}][url]" value="{{ $piUrl }}" maxlength="500" placeholder="https://…">
                                    </td>
                                    <td>
                                        <input type="file" class="form-control payment-icon-file" name="payment_icon_image_{{ $piIndex }}" accept="image/*">
                                    </td>
                                    <td class="text-center">
                                        @if (! empty($piPreview))
                                            <img src="{{ $piPreview }}" alt="" class="payment-icon-preview" style="max-height: 32px; max-width: 64px;">
                                        @else
                                            <span class="text-muted">—</span>
                                        @endif
                                    </td>
                                    <td class="text-center">
                                        <button type="button" class="btn btn-danger btn-xs remove-payment-icon" title="Remove">&times;</button>
                                    </td>
                                </tr>
                            @empty
                            @endforelse
                        </tbody>
                    </table>
                </div>
                <button type="button" class="btn btn-default btn-sm" id="add_payment_icon_row">
                    <i class="fa fa-plus"></i> Add payment icon
                </button>

                <hr>
                <h4>Payment gateway</h4>
                <div class="checkbox">
                    <label>
                        {!! Form::checkbox('gateway_enabled', 1, $settings['gateway']['enabled'] ?? false) !!} Enable online payments
                    </label>
                </div>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('gateway_provider', 'Provider') !!}
                            {!! Form::select('gateway_provider', ['' => '—', 'fawry' => 'FawryPay', 'geidea' => 'Geidea', 'myfatoorah' => 'MyFatoorah', 'paymob' => 'Paymob'], $settings['gateway']['provider'] ?? '', ['class' => 'form-control', 'id' => 'gateway_provider']) !!}
                        </div>
                    </div>
                </div>
                <div id="gateway_fawry_fields">
                    @php
                        $fawry = $settings['gateway']['fawry'] ?? [];
                        $webhookUrl = url('/api/storefront/v1/payments/fawry/webhook');
                    @endphp
                    <div class="alert alert-info">
                        Fawry callback URL (register in Fawry dashboard): <strong>{{ $webhookUrl }}</strong>
                    </div>
                    <div class="row">
                        <div class="col-md-4">
                            <div class="form-group">
                                {!! Form::label('fawry_merchant_code', 'Merchant code') !!}
                                {!! Form::text('fawry_merchant_code', $fawry['merchant_code'] ?? '', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="form-group">
                                {!! Form::label('fawry_security_key', 'Security key (leave blank to keep current)') !!}
                                {!! Form::password('fawry_security_key', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                            </div>
                        </div>
                        <div class="col-md-4">
                            <div class="checkbox" style="margin-top: 28px;">
                                <label>
                                    {!! Form::checkbox('fawry_staging', 1, $fawry['staging'] ?? false) !!} Use staging environment
                                </label>
                            </div>
                        </div>
                    </div>
                </div>
                {{-- Geidea: both key pairs + mode toggle. Passwords stay blank to keep the stored value. --}}
                <div id="gateway_geidea_fields">
                    @php
                        $geidea = $settings['gateway']['geidea'] ?? [];
                        $geideaWebhookUrl = url('/api/storefront/v1/payments/geidea/webhook');
                        $geideaMode = ($geidea['mode'] ?? 'test') === 'live' ? 'live' : 'test';
                    @endphp
                    <div class="alert alert-info">
                        Geidea callback URL (sent on each session, no portal registration required):
                        <strong>{{ $geideaWebhookUrl }}</strong>
                        <br>Use HTTPS. Test and live share this URL; isolation is the HMAC key for the mode stored on the order.
                    </div>
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_mode', 'Mode') !!}
                                {!! Form::select('geidea_mode', ['test' => 'Test', 'live' => 'Live'], $geideaMode, ['class' => 'form-control']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_region', 'Region') !!}
                                {!! Form::select('geidea_region', ['EGY-PROD' => 'Egypt (EGY-PROD)', 'KSA-PROD' => 'KSA (KSA-PROD)', 'UAE-PROD' => 'UAE (UAE-PROD)'], $geidea['region'] ?? 'EGY-PROD', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_currency', 'Currency') !!}
                                {!! Form::text('geidea_currency', $geidea['currency'] ?? 'EGP', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_language', 'HPP language') !!}
                                {!! Form::select('geidea_language', ['en' => 'English', 'ar' => 'Arabic'], $geidea['language'] ?? 'en', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                    </div>
                    <h5>Test credentials {{ $geideaMode === 'test' ? '(active)' : '' }}</h5>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('geidea_test_public_key', 'Test merchant public key') !!}
                                {!! Form::text('geidea_test_public_key', $geidea['test_public_key'] ?? '', ['class' => 'form-control', 'autocomplete' => 'off']) !!}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('geidea_test_api_password', 'Test API password (leave blank to keep current)') !!}
                                {!! Form::password('geidea_test_api_password', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                            </div>
                        </div>
                    </div>
                    <h5>Live credentials {{ $geideaMode === 'live' ? '(active)' : '' }}</h5>
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('geidea_live_public_key', 'Live merchant public key') !!}
                                {!! Form::text('geidea_live_public_key', $geidea['live_public_key'] ?? '', ['class' => 'form-control', 'autocomplete' => 'off']) !!}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('geidea_live_api_password', 'Live API password (leave blank to keep current)') !!}
                                {!! Form::password('geidea_live_api_password', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                            </div>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_ui_mode', 'Checkout UI') !!}
                                {!! Form::select('geidea_ui_mode', ['modal' => 'Modal', 'dropin' => 'Drop-in'], $geidea['ui_mode'] ?? 'modal', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_hpp_profile', 'HPP profile') !!}
                                {!! Form::select('geidea_hpp_profile', ['simple' => 'Simple', 'compressed' => 'Compressed'], $geidea['hpp_profile'] ?? 'simple', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_header_color', 'Header color') !!}
                                {!! Form::text('geidea_header_color', $geidea['header_color'] ?? '', ['class' => 'form-control', 'placeholder' => '#FF4D00']) !!}
                            </div>
                        </div>
                        <div class="col-md-3">
                            <div class="form-group">
                                {!! Form::label('geidea_logo_url', 'Logo URL (https)') !!}
                                {!! Form::text('geidea_logo_url', $geidea['logo_url'] ?? '', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                    </div>
                    <div class="checkbox">
                        <label>
                            {!! Form::checkbox('geidea_hide_geidea_logo', 1, $geidea['hide_geidea_logo'] ?? false) !!} Hide Geidea logo
                        </label>
                    </div>
                    {{-- Email / phone / address are always hidden on the HPP: checkout collects them and sends them on the session. --}}
                    <p class="help-block">The Geidea payment form shows card fields only; checkout name, email, phone and address are sent with the payment session.</p>
                    <div class="checkbox">
                        <label>
                            {!! Form::checkbox('geidea_receipt_page', 1, $geidea['receipt_page'] ?? false) !!} Show Geidea receipt page
                        </label>
                    </div>
                </div>
                <div id="gateway_legacy_fields" class="row">
                    <div class="col-md-8">
                        <div class="form-group">
                            {!! Form::label('gateway_api_key', 'Legacy API key (other providers; leave blank to keep current)') !!}
                            {!! Form::password('gateway_api_key', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                        </div>
                    </div>
                </div>
            </div>

            {{-- Newsletter: Mailchimp / MailerLite / AWeber --}}
            <div class="tab-pane" id="tab_newsletter">
                @php $newsletter = $settings['newsletter'] ?? []; @endphp
                <h4>Footer newsletter signup</h4>
                <p class="help-block">
                    When enabled with a configured provider, the storefront footer shows an email subscribe form.
                    Secrets are encrypted at rest; leave secret fields blank to keep the current value.
                </p>
                <div class="checkbox">
                    <label>
                        {!! Form::checkbox('newsletter_enabled', 1, $newsletter['enabled'] ?? false) !!} Enable newsletter signup
                    </label>
                </div>
                <div class="checkbox">
                    <label>
                        {!! Form::checkbox('newsletter_double_opt_in', 1, $newsletter['double_opt_in'] ?? true) !!}
                        Prefer double opt-in (confirmation email) when the provider supports it
                    </label>
                </div>
                <div class="row">
                    <div class="col-md-4">
                        <div class="form-group">
                            {!! Form::label('newsletter_provider', 'Provider') !!}
                            {!! Form::select('newsletter_provider', [
                                '' => '— Select —',
                                'mailchimp' => 'Mailchimp',
                                'mailerlite' => 'MailerLite',
                                'aweber' => 'AWeber',
                            ], $newsletter['provider'] ?? '', ['class' => 'form-control', 'id' => 'newsletter_provider']) !!}
                        </div>
                    </div>
                </div>

                <div id="newsletter_mailchimp_fields" class="newsletter-provider-fields">
                    <h4>Mailchimp</h4>
                    @php $mc = $newsletter['mailchimp'] ?? []; @endphp
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('newsletter_mailchimp_api_key', 'API key (leave blank to keep current)') !!}
                                {!! Form::password('newsletter_mailchimp_api_key', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                                <p class="help-block">Format: <code>xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx-usX</code></p>
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('newsletter_mailchimp_audience_id', 'Audience / list ID') !!}
                                {!! Form::text('newsletter_mailchimp_audience_id', $mc['audience_id'] ?? '', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                    </div>
                </div>

                <div id="newsletter_mailerlite_fields" class="newsletter-provider-fields">
                    <h4>MailerLite</h4>
                    @php $ml = $newsletter['mailerlite'] ?? []; @endphp
                    <div class="row">
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('newsletter_mailerlite_api_token', 'API token (leave blank to keep current)') !!}
                                {!! Form::password('newsletter_mailerlite_api_token', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('newsletter_mailerlite_group_id', 'Group ID (optional)') !!}
                                {!! Form::text('newsletter_mailerlite_group_id', $ml['group_id'] ?? '', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                    </div>
                </div>

                <div id="newsletter_aweber_fields" class="newsletter-provider-fields">
                    <h4>AWeber</h4>
                    <p class="help-block">Create an AWeber developer app and paste a valid OAuth access token. Double opt-in is also controlled in the AWeber list settings.</p>
                    @php $aw = $newsletter['aweber'] ?? []; @endphp
                    <div class="row">
                        <div class="col-md-12">
                            <div class="form-group">
                                {!! Form::label('newsletter_aweber_access_token', 'Access token (leave blank to keep current)') !!}
                                {!! Form::password('newsletter_aweber_access_token', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('newsletter_aweber_account_id', 'Account ID') !!}
                                {!! Form::text('newsletter_aweber_account_id', $aw['account_id'] ?? '', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                        <div class="col-md-6">
                            <div class="form-group">
                                {!! Form::label('newsletter_aweber_list_id', 'List ID') !!}
                                {!! Form::text('newsletter_aweber_list_id', $aw['list_id'] ?? '', ['class' => 'form-control']) !!}
                            </div>
                        </div>
                    </div>
                </div>
            </div>

            {{-- Security: Turnstile --}}
            <div class="tab-pane" id="tab_security">
                <h4>Spam protection (Cloudflare Turnstile)</h4>
                <p class="help-block">When both site key and secret key are saved, the contact, registration, and newsletter forms require Turnstile verification.</p>
                @php $turnstile = $settings['turnstile'] ?? []; @endphp
                <div class="row">
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('turnstile_site_key', 'Site key') !!}
                            {!! Form::text('turnstile_site_key', $turnstile['site_key'] ?? '', ['class' => 'form-control', 'autocomplete' => 'off']) !!}
                        </div>
                    </div>
                    <div class="col-md-6">
                        <div class="form-group">
                            {!! Form::label('turnstile_secret_key', 'Secret key (leave blank to keep current)') !!}
                            {!! Form::password('turnstile_secret_key', ['class' => 'form-control', 'autocomplete' => 'new-password']) !!}
                        </div>
                    </div>
                </div>
            </div>
        </div>

        <div class="box-footer" style="border-top: 1px solid #f4f4f4; padding: 10px 15px;" id="storefront_settings_footer">
            <button type="submit" class="btn btn-primary pull-right" id="storefront_save_settings_btn">Save settings</button>
            <p class="text-muted pull-right" id="storefront_homepage_save_hint" style="display:none;margin:6px 12px 0 0;">
                Use <strong>Save homepage</strong> above — this button is hidden on the Homepage tab.
            </p>
        </div>
    </div>

    {!! Form::close() !!}
</section>
@endsection

@section('javascript')
<link rel="stylesheet" href="{{ asset('css/storefront-homepage-builder.css') }}?v=8">
<script src="https://unpkg.com/vue@3.5.13/dist/vue.global.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sortablejs@1.15.6/Sortable.min.js"></script>
<script src="{{ asset('js/storefront-homepage-builder.js') }}?v=25"></script>
<script src="{{ asset('js/storefront-shop-menu-builder.js') }}?v=3"></script>
<style>
.sf-shop-menu-tree > .sf-shop-menu-item { margin-bottom: 10px; }
.sf-shop-menu-handle { cursor: grab; user-select: none; }
.sf-shop-menu-children { padding-inline-start: 12px; border-inline-start: 2px dashed #ddd; }
.sf-shop-menu-children .sf-shop-menu-item { margin-bottom: 8px; }
.sf-shop-menu-children .sf-shop-menu-item--group { border-color: #337ab7; }
.sf-shop-menu-item--group > .panel-body { background: #fafafa; }
.sf-shop-menu-children .sf-shop-menu-item--group > .panel-body { background: #f5f8fb; }
.sf-shop-menu-item--indent-hint { outline: 1px dashed #337ab7; }
.sf-shop-menu-item--outdent-hint { outline: 1px dashed #a94442; }
</style>
<script type="text/javascript">
    $(document).ready(function () {
        $('.select2').select2();

        var zeroOnlinePreviewUrl = @json(route('storefront.settings.zero-online-stock.preview'));
        var zeroOnlinePhrase = 'ZERO ONLINE STOCK';

        function syncZeroOnlineSubmit() {
            var ready = $('#storefront_zero_online_stock_backup').is(':checked')
                && $.trim($('#storefront_zero_online_stock_confirm').val()) === zeroOnlinePhrase
                && $('#storefront_zero_online_stock_preview').data('ready') === 1;
            $('#storefront_zero_online_stock_submit').prop('disabled', !ready);
        }

        function renderZeroOnlinePreview(data) {
            var html = '<p><strong>Online location:</strong> ' + $('<div>').text(data.online_location_name).html() + '</p>';
            html += '<p><strong>Listed products:</strong> ' + data.listed_product_count + '</p>';
            html += '<p><strong>Online screen qty:</strong> ' + data.online_vld_units + '</p>';
            html += '<p><strong>Online sellable qty:</strong> ' + data.online_sellable_units + '</p>';
            html += '<p><strong>Variations to adjust:</strong> ' + data.adjust_variation_count + '</p>';
            if (data.align_variation_count > 0) {
                html += '<p><strong>Variations to align first:</strong> ' + data.align_variation_count + '</p>';
            }
            if (!data.online_is_selling_location) {
                html += '<p class="text-danger">Online is not a storefront selling location, so shop qty will not change.</p>';
            }
            if (data.other_selling_location_names && data.other_selling_location_names.length) {
                html += '<p class="text-danger">Selling qty also comes from ' + $('<div>').text(data.other_selling_location_names.join(', ')).html()
                    + '. Those branches keep their stock, so some products can stay in stock on the shop. Remaining other-location qty: '
                    + data.other_selling_vld_units + '.</p>';
            }
            if (data.untracked_listed_count > 0) {
                html += '<p class="text-warning">' + data.untracked_listed_count + ' listed products do not manage stock and stay available online.</p>';
            }
            $('#storefront_zero_online_stock_preview').html(html).data('ready', 1);
            syncZeroOnlineSubmit();
        }

        $('#storefront_zero_online_stock_modal').on('show.bs.modal', function () {
            $('#storefront_zero_online_stock_preview').html('Loading preview…').data('ready', 0);
            $('#storefront_zero_online_stock_submit').prop('disabled', true);
            $.getJSON(zeroOnlinePreviewUrl)
                .done(function (res) {
                    if (!res.success) {
                        $('#storefront_zero_online_stock_preview').html($('<div>').text(res.msg || 'Could not load preview.').html());
                        return;
                    }
                    renderZeroOnlinePreview(res.data);
                })
                .fail(function (xhr) {
                    var msg = (xhr.responseJSON && xhr.responseJSON.msg) ? xhr.responseJSON.msg : 'Could not load preview.';
                    $('#storefront_zero_online_stock_preview').html($('<div>').text(msg).html());
                });
        });
        $('#storefront_zero_online_stock_backup, #storefront_zero_online_stock_confirm').on('change input', syncZeroOnlineSubmit);
        $('#storefront_zero_online_stock_form').on('submit', function () {
            $('#storefront_zero_online_stock_submit').prop('disabled', true);
        });

        // COD allowlist: search business customers; typing a full address also allows not-yet-registered emails.
        $('.js-cod-allowed-emails').each(function () {
            var $select = $(this);
            var emailPattern = /^[^\s@]+@[^\s@]+\.[^\s@]+$/;
            $select.select2({
                placeholder: $select.data('placeholder'),
                minimumInputLength: 2,
                tags: true,
                tokenSeparators: [',', ' '],
                createTag: function (params) {
                    var term = $.trim(params.term || '').toLowerCase();
                    return emailPattern.test(term) ? { id: term, text: term, newTag: true } : null;
                },
                ajax: {
                    url: $select.data('url'),
                    dataType: 'json',
                    delay: 250,
                    data: function (params) {
                        return { q: params.term };
                    },
                    processResults: function (data) {
                        return { results: (data && data.results) || [] };
                    }
                }
            });
        });

        // Homepage builder lives inside this form; hide page Save on that tab and block accidental submits.
        function syncHomepageTabSaveUi() {
            var onHomepage = $('#tab_homepage').hasClass('active');
            $('#storefront_save_settings_btn').toggle(!onHomepage);
            $('#storefront_homepage_save_hint').toggle(onHomepage);
        }
        $('a[data-toggle="tab"]', '#storefront_settings_tabs').on('shown.bs.tab', syncHomepageTabSaveUi);
        syncHomepageTabSaveUi();

        $('#storefront_settings_form').on('submit', function (e) {
            if ($('#tab_homepage').hasClass('active')) {
                e.preventDefault();
                if (typeof toastr !== 'undefined') {
                    toastr.warning('Use “Save homepage” on this tab to save section changes.');
                }
                return false;
            }
        });

        // Open the tab that matches a deep-link hash (e.g. #payment-icons-settings).
        function activateTabFromHash() {
            var hash = window.location.hash;
            if (!hash) {
                return;
            }
            var $target = $(hash);
            if (!$target.length) {
                return;
            }
            var $pane = $target.closest('.tab-pane');
            if (!$pane.length) {
                return;
            }
            $('a[href="#' + $pane.attr('id') + '"]', '#storefront_settings_tabs').tab('show');
        }
        activateTabFromHash();
        $(window).on('hashchange', activateTabFromHash);

        // Keep the accent color text field and native color picker in sync.
        var accentText = $('#theme_accent_color');
        var accentPicker = $('#theme_accent_color_picker');

        accentPicker.on('input change', function () {
            accentText.val($(this).val());
        });

        accentText.on('input change', function () {
            var val = $(this).val();
            if (/^#([0-9a-fA-F]{6})$/.test(val)) {
                accentPicker.val(val);
            }
        });

        function toggleGatewayFields() {
            var provider = $('#gateway_provider').val();
            $('#gateway_fawry_fields').toggle(provider === 'fawry');
            $('#gateway_geidea_fields').toggle(provider === 'geidea');
            $('#gateway_legacy_fields').toggle(provider !== 'fawry' && provider !== 'geidea' && provider !== '');
        }

        $('#gateway_provider').on('change', toggleGatewayFields);
        toggleGatewayFields();

        function toggleNewsletterFields() {
            var provider = $('#newsletter_provider').val();
            $('.newsletter-provider-fields').hide();
            if (provider) {
                $('#newsletter_' + provider + '_fields').show();
            }
        }
        $('#newsletter_provider').on('change', toggleNewsletterFields);
        toggleNewsletterFields();

        // Footer payment icons — add / remove rows
        var paymentIconIndex = $('#payment_icons_tbody .payment-icon-row').length;

        function paymentIconRowHtml(index) {
            return '' +
                '<tr class="payment-icon-row" data-index="' + index + '">' +
                '<td>' +
                '<input type="text" class="form-control" name="payment_icons[' + index + '][label]" value="" maxlength="80" placeholder="e.g. Visa">' +
                '<input type="hidden" name="payment_icons[' + index + '][existing_image]" value="">' +
                '</td>' +
                '<td>' +
                '<input type="text" class="form-control payment-icon-url" name="payment_icons[' + index + '][url]" value="" maxlength="500" placeholder="https://…">' +
                '</td>' +
                '<td>' +
                '<input type="file" class="form-control payment-icon-file" name="payment_icon_image_' + index + '" accept="image/*">' +
                '</td>' +
                '<td class="text-center"><span class="text-muted">—</span></td>' +
                '<td class="text-center">' +
                '<button type="button" class="btn btn-danger btn-xs remove-payment-icon" title="Remove">&times;</button>' +
                '</td>' +
                '</tr>';
        }

        $('#add_payment_icon_row').on('click', function () {
            if ($('#payment_icons_tbody .payment-icon-row').length >= 20) {
                toastr.warning('Maximum 20 payment icons.');
                return;
            }
            $('#payment_icons_tbody').append(paymentIconRowHtml(paymentIconIndex));
            paymentIconIndex += 1;
        });

        $('#payment_icons_tbody').on('click', '.remove-payment-icon', function () {
            $(this).closest('tr').remove();
        });

        var aboutTeamIndex = $('#about_team_rows .about-team-row').length;
        var aboutTeamSocial = ['facebook', 'instagram', 'x', 'youtube', 'tiktok', 'linkedin', 'behance'];

        function aboutTeamRowHtml(index) {
            var socialHtml = '';
            aboutTeamSocial.forEach(function (key) {
                var label = key.charAt(0).toUpperCase() + key.slice(1);
                socialHtml +=
                    '<div class="col-md-3"><div class="form-group">' +
                    '<label>' + label + '</label>' +
                    '<input type="text" class="form-control input-sm" name="about_team[' + index + '][' + key + ']" value="" maxlength="500" placeholder="https://…">' +
                    '</div></div>';
            });

            return '' +
                '<div class="panel panel-default about-team-row" data-index="' + index + '">' +
                '<div class="panel-body">' +
                '<div class="row">' +
                '<div class="col-md-4"><div class="form-group"><label>Name</label>' +
                '<input type="text" class="form-control" name="about_team[' + index + '][name]" value="" maxlength="80">' +
                '<input type="hidden" name="about_team[' + index + '][existing_image]" value="">' +
                '</div></div>' +
                '<div class="col-md-4"><div class="form-group"><label>Role (EN)</label>' +
                '<input type="text" class="form-control" name="about_team[' + index + '][role_en]" value="" maxlength="80">' +
                '</div></div>' +
                '<div class="col-md-4"><div class="form-group"><label>Role (AR)</label>' +
                '<input type="text" class="form-control" name="about_team[' + index + '][role_ar]" value="" maxlength="80" dir="rtl">' +
                '</div></div>' +
                '</div>' +
                '<div class="row">' +
                '<div class="col-md-5"><div class="form-group"><label>Image URL (optional)</label>' +
                '<input type="text" class="form-control" name="about_team[' + index + '][url]" value="" maxlength="500" placeholder="https://…">' +
                '</div></div>' +
                '<div class="col-md-4"><div class="form-group"><label>Upload photo</label>' +
                '<input type="file" class="form-control" name="about_team_image_' + index + '" accept="image/*">' +
                '</div></div>' +
                '<div class="col-md-2 text-center"><span class="text-muted">No photo</span></div>' +
                '<div class="col-md-1 text-right">' +
                '<button type="button" class="btn btn-danger btn-xs remove-about-team" title="Remove">&times;</button>' +
                '</div></div>' +
                '<div class="row">' + socialHtml + '</div>' +
                '</div></div>';
        }

        $('#add_about_team_row').on('click', function () {
            if ($('#about_team_rows .about-team-row').length >= 12) {
                toastr.warning('Maximum 12 team members.');
                return;
            }
            $('#about_team_rows').append(aboutTeamRowHtml(aboutTeamIndex));
            aboutTeamIndex += 1;
        });

        $('#about_team_rows').on('click', '.remove-about-team', function () {
            $(this).closest('.about-team-row').remove();
        });

        var digitalPdpFaqIndex = $('#digital_pdp_faqs_rows .digital-pdp-faq-row').length;

        function digitalPdpFaqRowHtml(index) {
            return '' +
                '<div class="panel panel-default digital-pdp-faq-row" data-index="' + index + '">' +
                '<div class="panel-body">' +
                '<div class="row">' +
                '<div class="col-md-6"><div class="form-group"><label>Question (EN)</label>' +
                '<input type="text" class="form-control" name="digital_pdp_faqs[' + index + '][question_en]" value="" maxlength="200">' +
                '</div></div>' +
                '<div class="col-md-6"><div class="form-group"><label>Question (AR)</label>' +
                '<input type="text" class="form-control" name="digital_pdp_faqs[' + index + '][question_ar]" value="" maxlength="200" dir="rtl">' +
                '</div></div>' +
                '</div>' +
                '<div class="row">' +
                '<div class="col-md-6"><div class="form-group"><label>Answer (EN)</label>' +
                '<textarea class="form-control" name="digital_pdp_faqs[' + index + '][answer_en]" rows="3" maxlength="2000"></textarea>' +
                '</div></div>' +
                '<div class="col-md-6"><div class="form-group"><label>Answer (AR)</label>' +
                '<textarea class="form-control" name="digital_pdp_faqs[' + index + '][answer_ar]" rows="3" maxlength="2000" dir="rtl"></textarea>' +
                '</div></div>' +
                '</div>' +
                '<button type="button" class="btn btn-danger btn-xs remove-digital-pdp-faq">Remove</button>' +
                '</div></div>';
        }

        $('#add_digital_pdp_faq_row').on('click', function () {
            if ($('#digital_pdp_faqs_rows .digital-pdp-faq-row').length >= 20) {
                toastr.warning('Maximum 20 FAQ rows.');
                return;
            }
            $('#digital_pdp_faqs_rows').append(digitalPdpFaqRowHtml(digitalPdpFaqIndex));
            digitalPdpFaqIndex += 1;
        });

        $('#digital_pdp_faqs_rows').on('click', '.remove-digital-pdp-faq', function () {
            $(this).closest('.digital-pdp-faq-row').remove();
        });

        // Footer menu columns — add / remove links (max 12 per column)
        function footerLinkRowHtml(colIndex, linkIndex) {
            return '' +
                '<tr class="footer-link-row">' +
                '<td>' +
                '<input type="hidden" name="footer_columns[' + colIndex + '][links][' + linkIndex + '][id]" value="">' +
                '<input type="text" class="form-control input-sm" name="footer_columns[' + colIndex + '][links][' + linkIndex + '][label_en]" value="" maxlength="80">' +
                '</td>' +
                '<td>' +
                '<input type="text" class="form-control input-sm" name="footer_columns[' + colIndex + '][links][' + linkIndex + '][label_ar]" value="" maxlength="80" dir="rtl">' +
                '</td>' +
                '<td>' +
                '<input type="text" class="form-control input-sm" name="footer_columns[' + colIndex + '][links][' + linkIndex + '][url]" value="" maxlength="500" placeholder="/products or https://…">' +
                '</td>' +
                '<td class="text-center">' +
                '<button type="button" class="btn btn-danger btn-xs remove-footer-link" title="Remove">&times;</button>' +
                '</td>' +
                '</tr>';
        }

        $('#footer_columns_app').on('click', '.add-footer-link', function () {
            var $panel = $(this).closest('.footer-column-panel');
            var colIndex = $panel.data('col-index');
            var $tbody = $panel.find('.footer-links-tbody');
            if ($tbody.find('.footer-link-row').length >= 12) {
                toastr.warning('Maximum 12 links per column.');
                return;
            }
            var next = 0;
            $tbody.find('input[name*="[links]["][name$="[label_en]"]').each(function () {
                var m = String($(this).attr('name') || '').match(/\[links\]\[(\d+)\]/);
                if (m) {
                    next = Math.max(next, parseInt(m[1], 10) + 1);
                }
            });
            $tbody.append(footerLinkRowHtml(colIndex, next));
        });

        $('#footer_columns_app').on('click', '.remove-footer-link', function () {
            $(this).closest('tr').remove();
        });

        // Promotional banners — add / remove rows
        var bannerIndex = $('#banners_tbody .banner-row').length;

        function bannerRowHtml(index) {
            return '' +
                '<tr class="banner-row" data-index="' + index + '">' +
                '<td>' +
                '<input type="hidden" name="banners[' + index + '][id]" value="">' +
                '<select class="form-control banner-placement" name="banners[' + index + '][placement]">' +
                '<option value="home" selected>Home</option>' +
                '<option value="category">Category</option>' +
                '</select>' +
                '</td>' +
                '<td><input type="text" class="form-control banner-category-slug" name="banners[' + index + '][category_slug]" value="" maxlength="191" placeholder="e.g. playstation" disabled></td>' +
                '<td>' +
                '<input type="text" class="form-control" name="banners[' + index + '][title_en]" value="" maxlength="120" placeholder="EN alt/title">' +
                '<input type="text" class="form-control" name="banners[' + index + '][title_ar]" value="" maxlength="120" placeholder="AR" dir="rtl" style="margin-top:4px;">' +
                '</td>' +
                '<td><input type="text" class="form-control" name="banners[' + index + '][link]" value="" maxlength="500" placeholder="/products or https://…"></td>' +
                '<td>' +
                '<input type="text" class="form-control" name="banners[' + index + '][url]" value="" maxlength="500" placeholder="https://…">' +
                '<input type="hidden" name="banners[' + index + '][existing_image]" value="">' +
                '</td>' +
                '<td><input type="file" class="form-control" name="banner_image_' + index + '" accept="image/*"></td>' +
                '<td><input type="number" class="form-control" name="banners[' + index + '][sort_order]" value="' + index + '" min="0" max="999"></td>' +
                '<td class="text-center"><input type="checkbox" name="banners[' + index + '][enabled]" value="1" checked></td>' +
                '<td class="text-center"><span class="text-muted">—</span></td>' +
                '<td class="text-center"><button type="button" class="btn btn-danger btn-xs remove-banner" title="Remove">&times;</button></td>' +
                '</tr>';
        }

        function syncBannerCategorySlug($row) {
            var isCategory = $row.find('.banner-placement').val() === 'category';
            $row.find('.banner-category-slug').prop('disabled', !isCategory);
        }

        $('#add_banner_row').on('click', function () {
            if ($('#banners_tbody .banner-row').length >= 12) {
                toastr.warning('Maximum 12 banners.');
                return;
            }
            $('#banners_tbody').append(bannerRowHtml(bannerIndex));
            bannerIndex += 1;
        });

        $('#banners_tbody').on('click', '.remove-banner', function () {
            $(this).closest('tr').remove();
        });

        $('#banners_tbody').on('change', '.banner-placement', function () {
            syncBannerCategorySlug($(this).closest('tr'));
        });

        // ---- Shipping zones manager ----
        var zonesUrl = @json(action([\App\Http\Controllers\StorefrontShippingZoneController::class, 'index']));
        var csrfToken = $('meta[name="csrf-token"]').attr('content') || '{{ csrf_token() }}';

        // ---- Test email per notification inbox (tests the typed address, unsaved) ----
        $(document).on('click', '.js-storefront-test-email', function () {
            var $btn = $(this);
            if ($btn.prop('disabled')) {
                return;
            }
            var inputName = $btn.data('input');
            var email = inputName ? $.trim($('[name="' + inputName + '"]').val() || '') : '';
            var label = $btn.html();

            $btn.prop('disabled', true).html('<i class="fa fa-spinner fa-spin"></i> ' + @json(__('lang_v1.storefront_test_email_sending')));
            $.ajax({
                url: @json(route('storefront.settings.test-email')),
                method: 'POST',
                dataType: 'json',
                data: { type: $btn.data('type'), email: email },
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(function (res) {
                toastr.success(res.msg);
            }).fail(function (xhr) {
                var msg = xhr.responseJSON && xhr.responseJSON.msg
                    ? xhr.responseJSON.msg
                    : (xhr.status === 429 ? @json(__('lang_v1.storefront_test_email_throttled')) : @json(__('messages.something_went_wrong')));
                toastr.error(msg, '', { timeOut: 15000 });
            }).always(function () {
                $btn.prop('disabled', false).html(label);
            });
        });
        var sfZonesCache = [];
        var sfEgyptStates = [];
        var sfPickupLocations = [];

        function escapeHtml(str) {
            return $('<div>').text(str == null ? '' : String(str)).html();
        }

        function fillEgyptStatesSelect($select, selectedCodes) {
            selectedCodes = selectedCodes || [];
            if ($select.hasClass('select2-hidden-accessible')) {
                $select.select2('destroy');
            }
            var html = '';
            sfEgyptStates.forEach(function (st) {
                var sel = selectedCodes.indexOf(String(st.code)) !== -1 ? ' selected' : '';
                html += '<option value="' + escapeHtml(st.code) + '"' + sel + '>' + escapeHtml(st.name) + ' (' + escapeHtml(st.code) + ')</option>';
            });
            $select.html(html);
            $select.select2({
                width: '100%',
                placeholder: $select.data('placeholder') || 'Search…',
                allowClear: true
            });
        }

        function fillPickupLocationsSelect($select, selectedIds) {
            selectedIds = (selectedIds || []).map(Number);
            if ($select.hasClass('select2-hidden-accessible')) {
                $select.select2('destroy');
            }
            var html = '';
            sfPickupLocations.forEach(function (loc) {
                var sel = selectedIds.indexOf(Number(loc.id)) !== -1 ? ' selected' : '';
                html += '<option value="' + loc.id + '"' + sel + '>' + escapeHtml(loc.name) + '</option>';
            });
            $select.html(html);
            $select.select2({
                width: '100%',
                placeholder: $select.data('placeholder') || 'Search…',
                allowClear: true
            });
        }

        function locationLabel(zone) {
            if (zone.is_catch_all) return 'Catch-all';
            var locs = zone.locations || [];
            var states = locs.filter(function (l) { return l.type === 'state'; }).map(function (l) { return l.code; });
            var countries = locs.filter(function (l) { return l.type === 'country'; }).map(function (l) { return l.code; });
            if (states.length) {
                var names = states.map(function (code) {
                    var found = sfEgyptStates.find(function (s) { return String(s.code) === String(code); });
                    return found ? found.name : code;
                });
                return (countries[0] || 'EG') + ': ' + names.join(', ');
            }
            if (countries.length) return countries.join(', ') + ' (whole country)';
            return '—';
        }

        function renderZones(payload) {
            sfZonesCache = (payload && payload.zones) ? payload.zones : [];
            sfEgyptStates = (payload && payload.egypt_states) ? payload.egypt_states : sfEgyptStates;
            sfPickupLocations = (payload && payload.pickup_locations) ? payload.pickup_locations : sfPickupLocations;

            if (!sfZonesCache.length) {
                $('#storefront_shipping_zones_app').html('<p class="text-muted">No zones yet.</p>');
                return;
            }
            var html = '<div class="table-responsive"><table class="table table-bordered table-condensed"><thead><tr>' +
                '<th>Priority</th><th>Name</th><th>Locations</th><th>Methods</th><th></th></tr></thead><tbody>';
            sfZonesCache.forEach(function (zone) {
                var methodsHtml = (zone.methods || []).map(function (m) {
                    return '<div style="margin-bottom:4px;">' +
                        escapeHtml(m.type) + ' — ' + escapeHtml(m.title) + (m.is_enabled ? '' : ' <em>(off)</em>') +
                        ' <button type="button" class="btn btn-xs btn-default sf-edit-method" data-method-id="' + m.id + '" data-zone-id="' + zone.id + '">Edit</button>' +
                        ' <button type="button" class="btn btn-xs btn-danger sf-del-method" data-method-id="' + m.id + '">×</button>' +
                        '</div>';
                }).join('') || '—';
                html += '<tr data-zone-id="' + zone.id + '">' +
                    '<td>' + zone.priority + '</td>' +
                    '<td>' + escapeHtml(zone.name) + (zone.is_enabled ? '' : ' <em>(disabled)</em>') + '</td>' +
                    '<td><small>' + escapeHtml(locationLabel(zone)) + '</small></td>' +
                    '<td><small>' + methodsHtml + '</small></td>' +
                    '<td class="text-nowrap">' +
                    '<button type="button" class="btn btn-xs btn-primary sf-edit-zone" data-zone-id="' + zone.id + '">Edit zone</button> ' +
                    '<button type="button" class="btn btn-xs btn-default sf-add-method" data-zone-id="' + zone.id + '">+ Method</button> ' +
                    '<button type="button" class="btn btn-xs btn-danger sf-del-zone" data-zone-id="' + zone.id + '">Delete</button>' +
                    '</td></tr>';
            });
            html += '</tbody></table></div>';
            $('#storefront_shipping_zones_app').html(html);
        }

        function loadZones() {
            $('#storefront_shipping_zones_app').html('<p class="text-muted">Loading zones…</p>');
            $.getJSON(zonesUrl).done(function (res) {
                renderZones(res.data || {});
            }).fail(function () {
                $('#storefront_shipping_zones_app').html('<p class="text-danger">Could not load zones.</p>');
            });
        }

        function toggleCatchAllUi() {
            var catchAll = $('#sf_zone_catch_all').is(':checked');
            $('#sf_zone_locations_wrap').toggle(!catchAll);
        }

        function openZoneModal(zone) {
            if (zone) {
                $('#sf_zone_modal_title').text('Edit zone');
                $('#sf_zone_id').val(zone.id);
                $('#sf_zone_name').val(zone.name);
                $('#sf_zone_priority').val(zone.priority);
                $('#sf_zone_enabled').prop('checked', !!zone.is_enabled);
                $('#sf_zone_catch_all').prop('checked', !!zone.is_catch_all);
                var country = 'EG';
                var stateCodes = [];
                (zone.locations || []).forEach(function (l) {
                    if (l.type === 'country') country = l.code;
                    if (l.type === 'state') stateCodes.push(String(l.code));
                });
                $('#sf_zone_country').val(country);
                fillEgyptStatesSelect($('#sf_zone_states'), stateCodes);
            } else {
                $('#sf_zone_modal_title').text('Add zone');
                $('#sf_zone_id').val('');
                $('#sf_zone_name').val('');
                $('#sf_zone_priority').val(50);
                $('#sf_zone_enabled').prop('checked', true);
                $('#sf_zone_catch_all').prop('checked', false);
                $('#sf_zone_country').val('EG');
                fillEgyptStatesSelect($('#sf_zone_states'), []);
            }
            toggleCatchAllUi();
            $('#sf_zone_modal').modal('show');
        }

        function syncMethodTypeFields() {
            var type = $('#sf_method_type').val();
            $('#sf_method_flat_fields').toggle(type === 'flat_rate');
            $('#sf_method_free_fields').toggle(type === 'free_shipping');
            $('#sf_method_pickup_fields').toggle(type === 'local_pickup');
        }

        function openMethodModal(zoneId, method) {
            $('#sf_method_zone_id').val(zoneId);
            fillPickupLocationsSelect($('#sf_method_pickup_locations'), []);
            if (method) {
                $('#sf_method_modal_title').text('Edit method');
                $('#sf_method_id').val(method.id);
                $('#sf_method_type_wrap').hide();
                $('#sf_method_type').val(method.type);
                var i18n = method.title_i18n || {};
                $('#sf_method_title_en').val(i18n.en || method.title || '');
                $('#sf_method_title_ar').val(i18n.ar || '');
                $('#sf_method_enabled').prop('checked', !!method.is_enabled);
                var s = method.settings || {};
                $('#sf_method_cost').val(s.cost != null ? s.cost : 0);
                $('#sf_method_eta_min').val(s.eta_min_days != null ? s.eta_min_days : 2);
                $('#sf_method_eta_max').val(s.eta_max_days != null ? s.eta_max_days : 5);
                $('#sf_method_per_kg').val(s.cost_per_kg != null ? s.cost_per_kg : 0);
                $('#sf_method_min_amount').val(s.min_amount != null ? s.min_amount : 1500);
                $('#sf_method_pickup_cost').val(s.cost != null ? s.cost : 0);
                fillPickupLocationsSelect($('#sf_method_pickup_locations'), s.location_ids || []);
            } else {
                $('#sf_method_modal_title').text('Add method');
                $('#sf_method_id').val('');
                $('#sf_method_type_wrap').show();
                $('#sf_method_type').val('flat_rate');
                $('#sf_method_title_en').val('Standard delivery');
                $('#sf_method_title_ar').val('');
                $('#sf_method_enabled').prop('checked', true);
                $('#sf_method_cost').val(50);
                $('#sf_method_eta_min').val(2);
                $('#sf_method_eta_max').val(5);
                $('#sf_method_per_kg').val(0);
                $('#sf_method_min_amount').val(1500);
                $('#sf_method_pickup_cost').val(0);
            }
            syncMethodTypeFields();
            $('#sf_method_modal').modal('show');
        }

        function buildMethodSettings(type) {
            if (type === 'flat_rate') {
                return {
                    cost: parseFloat($('#sf_method_cost').val() || '0'),
                    cost_per_item: 0,
                    cost_per_kg: parseFloat($('#sf_method_per_kg').val() || '0'),
                    eta_min_days: parseInt($('#sf_method_eta_min').val() || '0', 10),
                    eta_max_days: parseInt($('#sf_method_eta_max').val() || '0', 10),
                    class_costs: {}
                };
            }
            if (type === 'free_shipping') {
                return {
                    requires: 'min_amount',
                    min_amount: parseFloat($('#sf_method_min_amount').val() || '0')
                };
            }
            var ids = ($('#sf_method_pickup_locations').val() || []).map(function (v) { return parseInt(v, 10); });
            return {
                cost: parseFloat($('#sf_method_pickup_cost').val() || '0'),
                location_ids: ids
            };
        }

        $('#sf_shipping_reload_zones').on('click', loadZones);
        loadZones();

        $('#sf_zone_catch_all').on('change', toggleCatchAllUi);
        $('#sf_method_type').on('change', syncMethodTypeFields);

        $('#sf_shipping_add_zone').on('click', function () {
            openZoneModal(null);
        });

        $('#storefront_shipping_zones_app').on('click', '.sf-edit-zone', function () {
            var id = Number($(this).data('zone-id'));
            var zone = sfZonesCache.find(function (z) { return Number(z.id) === id; });
            if (zone) openZoneModal(zone);
        });

        $('#sf_zone_save').on('click', function () {
            var id = $('#sf_zone_id').val();
            var catchAll = $('#sf_zone_catch_all').is(':checked');
            var locations = [];
            if (!catchAll) {
                var country = ($('#sf_zone_country').val() || 'EG').trim().toUpperCase();
                locations.push({ type: 'country', code: country });
                var states = $('#sf_zone_states').val() || [];
                states.forEach(function (code) {
                    locations.push({ type: 'state', code: code });
                });
            }
            var payload = {
                name: ($('#sf_zone_name').val() || '').trim(),
                priority: parseInt($('#sf_zone_priority').val() || '50', 10),
                is_enabled: $('#sf_zone_enabled').is(':checked'),
                is_catch_all: catchAll,
                locations: locations
            };
            if (!payload.name) {
                toastr.error('Zone name is required');
                return;
            }
            var req = id
                ? { url: '/storefront/shipping/zones/' + id, method: 'PUT' }
                : { url: @json(action([\App\Http\Controllers\StorefrontShippingZoneController::class, 'store'])), method: 'POST' };
            $.ajax({
                url: req.url,
                method: req.method,
                data: JSON.stringify(payload),
                contentType: 'application/json',
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(function () {
                $('#sf_zone_modal').modal('hide');
                loadZones();
                toastr.success('Zone saved');
            }).fail(function () { toastr.error('Could not save zone'); });
        });

        $('#storefront_shipping_zones_app').on('click', '.sf-del-zone', function () {
            if (!confirm('Delete this zone and its methods?')) return;
            var id = $(this).data('zone-id');
            $.ajax({
                url: '/storefront/shipping/zones/' + id,
                method: 'DELETE',
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(loadZones);
        });

        $('#storefront_shipping_zones_app').on('click', '.sf-add-method', function () {
            openMethodModal($(this).data('zone-id'), null);
        });

        $('#storefront_shipping_zones_app').on('click', '.sf-edit-method', function () {
            var zoneId = Number($(this).data('zone-id'));
            var methodId = Number($(this).data('method-id'));
            var zone = sfZonesCache.find(function (z) { return Number(z.id) === zoneId; });
            var method = zone && (zone.methods || []).find(function (m) { return Number(m.id) === methodId; });
            if (method) openMethodModal(zoneId, method);
        });

        $('#storefront_shipping_zones_app').on('click', '.sf-del-method', function () {
            if (!confirm('Delete this shipping method?')) return;
            var id = $(this).data('method-id');
            $.ajax({
                url: '/storefront/shipping/methods/' + id,
                method: 'DELETE',
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(loadZones);
        });

        $('#sf_method_save').on('click', function () {
            var methodId = $('#sf_method_id').val();
            var zoneId = $('#sf_method_zone_id').val();
            var type = $('#sf_method_type').val();
            var titleEn = ($('#sf_method_title_en').val() || '').trim();
            var titleAr = ($('#sf_method_title_ar').val() || '').trim();
            if (!titleEn) {
                toastr.error('Title (EN) is required');
                return;
            }
            var payload = {
                title: titleEn,
                title_en: titleEn,
                title_ar: titleAr || titleEn,
                is_enabled: $('#sf_method_enabled').is(':checked'),
                settings: buildMethodSettings(methodId ? ($('#sf_method_type').val()) : type)
            };
            if (!methodId) {
                payload.type = type;
            } else {
                // Keep settings type fields based on existing type select (hidden when editing).
                payload.settings = buildMethodSettings($('#sf_method_type').val());
            }
            var req = methodId
                ? { url: '/storefront/shipping/methods/' + methodId, method: 'PUT' }
                : { url: '/storefront/shipping/zones/' + zoneId + '/methods', method: 'POST' };
            $.ajax({
                url: req.url,
                method: req.method,
                data: JSON.stringify(payload),
                contentType: 'application/json',
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(function () {
                $('#sf_method_modal').modal('hide');
                loadZones();
                toastr.success('Method saved');
            }).fail(function () { toastr.error('Could not save method'); });
        });

        // Shipping classes
        var classesUrl = @json(action([\App\Http\Controllers\StorefrontShippingZoneController::class, 'classesIndex']));
        function renderClasses(payload) {
            var classes = (payload && payload.classes) ? payload.classes : [];
            if (!classes.length) {
                $('#storefront_shipping_classes_app').html('<p class="text-muted">No shipping classes yet.</p>');
                return;
            }
            var html = '<ul class="list-unstyled">';
            classes.forEach(function (c) {
                var requiresShipping = c.requires_shipping !== false && c.requires_shipping !== 0;
                html += '<li style="margin-bottom:6px;">' +
                    escapeHtml(c.name + (c.slug ? ' (' + c.slug + ')' : '')) +
                    ' <label style="font-weight:normal;margin:0 8px;">' +
                    '<input type="checkbox" class="sf-class-requires-shipping" data-id="' + c.id + '"' + (requiresShipping ? ' checked' : '') + '> Requires shipping' +
                    '</label>' +
                    (requiresShipping ? '' : '<span class="label label-info">No shipping at checkout</span> ') +
                    '<button type="button" class="btn btn-xs btn-danger sf-del-class" data-id="' + c.id + '">Delete</button></li>';
            });
            html += '</ul>';
            $('#storefront_shipping_classes_app').html(html);
        }
        function loadClasses() {
            $.getJSON(classesUrl).done(function (res) {
                renderClasses(res.data || {});
            });
        }
        loadClasses();
        $('#sf_shipping_add_class').on('click', function () {
            var name = prompt('Shipping class name (e.g. Bulky)');
            if (!name) return;
            $.ajax({
                url: @json(action([\App\Http\Controllers\StorefrontShippingZoneController::class, 'storeClass'])),
                method: 'POST',
                data: JSON.stringify({ name: name }),
                contentType: 'application/json',
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(loadClasses).fail(function () { toastr.error('Could not create class'); });
        });
        $('#storefront_shipping_classes_app').on('change', '.sf-class-requires-shipping', function () {
            var $box = $(this);
            $box.prop('disabled', true);
            $.ajax({
                url: '/storefront/shipping/classes/' + $box.data('id'),
                method: 'PUT',
                data: JSON.stringify({ requires_shipping: $box.is(':checked') }),
                contentType: 'application/json',
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(function () {
                toastr.success('Shipping class updated');
                loadClasses();
            }).fail(function () {
                toastr.error('Could not update shipping class');
                $box.prop('checked', !$box.is(':checked')).prop('disabled', false);
            });
        });
        $('#storefront_shipping_classes_app').on('click', '.sf-del-class', function () {
            if (!confirm('Delete this shipping class?')) return;
            var id = $(this).data('id');
            $.ajax({
                url: '/storefront/shipping/classes/' + id,
                method: 'DELETE',
                headers: { 'X-CSRF-TOKEN': csrfToken },
            }).done(loadClasses);
        });
    });
</script>
@endsection
