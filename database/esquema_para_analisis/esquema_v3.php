<?php

// Generado por scripts/esquema_para_larastan.php para Larastan; no se edita ni se corre.

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ad_campaigns', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('advertiser_id');
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('objective');
            $table->date('starts_at');
            $table->date('ends_at');
            $table->decimal('budget');
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('state');
        });

        Schema::create('address_aliases', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name')->nullable();
            $table->integer('alias_id');
        });

        Schema::create('advertisers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->bigInteger('business_id')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone')->nullable();
            $table->string('tax_id')->nullable();
            $table->string('notes')->nullable();
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('state');
        });

        Schema::create('area_modules', function (Blueprint $table) {
            $table->bigInteger('area_id');
            $table->string('module');
            $table->boolean('can_view');
            $table->boolean('can_manage');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('areas', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('code');
            $table->string('name');
            $table->string('description')->nullable();
            $table->boolean('is_system');
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('deleted_at')->nullable();
            $table->integer('state');
        });

        Schema::create('banner_events', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('banner_id');
            $table->string('type');
            $table->bigInteger('user_id')->nullable();
            $table->string('platform')->nullable();
            $table->string('ip')->nullable();
            $table->date('event_date');
            $table->timestamp('created_at');
            $table->date('day');
        });

        Schema::create('banners', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('campaign_id')->nullable();
            $table->string('title');
            $table->string('subtitle')->nullable();
            $table->string('placement');
            $table->string('platform');
            $table->string('link_type');
            $table->string('link_value')->nullable();
            $table->bigInteger('priority');
            $table->date('starts_at')->nullable();
            $table->date('ends_at')->nullable();
            $table->json('target_municipalities')->nullable();
            $table->json('target_complexes')->nullable();
            $table->json('target_business_categories')->nullable();
            $table->json('target_roles')->nullable();
            $table->bigInteger('impressions_count');
            $table->bigInteger('clicks_count');
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('state');
        });

        Schema::create('bold_terminals', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->string('serial');
            $table->string('model');
            $table->string('name')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('deleted_at')->nullable();
            $table->boolean('en_mostrador');
        });

        Schema::create('business_cash_handovers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->decimal('amount');
            $table->string('note')->nullable();
            $table->string('status');
            $table->bigInteger('registered_by')->nullable();
            $table->bigInteger('resolved_by')->nullable();
            $table->string('resolution_note')->nullable();
            $table->string('client_key')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('resolved_at')->nullable();
        });

        Schema::create('business_categories', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('description')->nullable();
            $table->string('image')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('business_category_fields', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_category_id');
            $table->string('name');
            $table->string('data_type');
            $table->json('options')->nullable();
            $table->boolean('required');
            $table->integer('position');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('business_couriers', function (Blueprint $table) {
            $table->bigInteger('business_id');
            $table->bigInteger('courier_id');
            $table->smallInteger('status');
            $table->integer('busines_id');
            $table->integer('domiciliary_id');
            $table->integer('state');
        });

        Schema::create('business_customers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('user_id');
            $table->timestamp('created_at');
            $table->bigInteger('address_id')->nullable();
            $table->boolean('is_employee');
            $table->integer('busines_id');
        });

        Schema::create('business_disabled_modules', function (Blueprint $table) {
            $table->bigInteger('business_id');
            $table->string('module');
            $table->string('reason')->nullable();
            $table->bigInteger('disabled_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('business_expenses', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->string('type');
            $table->string('name');
            $table->decimal('amount');
            $table->string('frequency');
            $table->date('starts_at');
            $table->date('ends_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('gasto_id');
            $table->integer('busines_id');
            $table->string('nombre');
            $table->decimal('monto');
            $table->date('desde');
            $table->date('hasta')->nullable();
        });

        Schema::create('business_field_values', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('field_id');
            $table->string('value')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('business_hour_exceptions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->date('exception_date');
            $table->boolean('is_closed');
            $table->time('opens_at')->nullable();
            $table->time('closes_at')->nullable();
            $table->string('reason')->nullable();
        });

        Schema::create('business_hour_intervals', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->smallInteger('day_of_week');
            $table->time('opens_at');
            $table->time('closes_at');
            $table->boolean('is_active');
        });

        Schema::create('business_inventory_settings', function (Blueprint $table) {
            $table->bigInteger('business_id');
            $table->boolean('low_stock_alerts');
            $table->boolean('expiry_alerts');
            $table->integer('expiry_days');
            $table->boolean('waitlist');
            $table->boolean('purchases');
            $table->integer('default_min_stock');
            $table->bigInteger('updated_by')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('business_memberships', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->bigInteger('business_id');
            $table->bigInteger('role_id');
            $table->string('role_scope')->nullable();
            $table->boolean('is_active');
            $table->timestamp('created_at');
            $table->json('permissions')->nullable();
            $table->timestamp('last_seen_at')->nullable();
        });

        Schema::create('business_owners', function (Blueprint $table) {
            $table->bigInteger('owner_id');
            $table->bigInteger('business_id');
            $table->smallInteger('status');
            $table->integer('busines_id');
            $table->integer('state');
        });

        Schema::create('business_products', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('product_id');
            $table->bigInteger('category_id')->nullable();
            $table->decimal('price');
            $table->string('sale_unit');
            $table->decimal('min_qty')->nullable();
            $table->decimal('step_qty')->nullable();
            $table->boolean('allows_value_based_sale');
            $table->decimal('qualification');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->decimal('unit_cost')->nullable();
            $table->boolean('is_active');
            $table->string('sku')->nullable();
            $table->string('currency');
            $table->string('display_unit')->nullable();
            $table->decimal('min_stock')->nullable();
            $table->decimal('avg_cost')->nullable();
            $table->integer('busines_products_id');
            $table->integer('busines_id');
            $table->integer('products_id');
            $table->boolean('por_valor');
        });

        Schema::create('business_reviews', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('buyer_id')->nullable();
            $table->decimal('qualification');
            $table->string('comment')->nullable();
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('sale_id')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->bigInteger('hidden_by')->nullable();
            $table->string('hidden_reason')->nullable();
            $table->integer('reviews_id');
            $table->integer('busines_id');
            $table->integer('state');
        });

        Schema::create('business_staff_log', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('user_id')->nullable();
            $table->string('action');
            $table->string('method');
            $table->string('path');
            $table->smallInteger('status');
            $table->json('detail')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('business_suppliers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('supplier_id');
            $table->boolean('is_active');
            $table->timestamp('created_at');
        });

        Schema::create('business_user_favorites', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->bigInteger('business_id');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('busines_id');
        });

        Schema::create('businesses', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->decimal('qualification');
            $table->string('logo')->nullable();
            $table->string('description')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->bigInteger('municipality_id')->nullable();
            $table->bigInteger('business_category_id')->nullable();
            $table->decimal('max_courier_cash')->nullable();
            $table->decimal('credit_debt_cap')->nullable();
            $table->boolean('is_active');
            $table->boolean('is_accepting_orders');
            $table->timestamp('accepting_changed_at')->nullable();
            $table->timestamp('accepting_until')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('organization_id');
            $table->string('timezone');
            $table->string('currency');
            $table->string('approval_status');
            $table->bigInteger('approval_reviewed_by')->nullable();
            $table->timestamp('approval_reviewed_at')->nullable();
            $table->string('approval_rejection_reason')->nullable();
            $table->boolean('sells_with_inventory');
            $table->bigInteger('complex_id')->nullable();
            $table->integer('busines_id');
            $table->integer('type')->nullable();
            $table->boolean('state');
            $table->boolean('accepting_orders');
        });

        Schema::create('buyers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->decimal('qualification');
            $table->boolean('is_complex_resident');
            $table->smallInteger('status');
            $table->integer('buyer_id');
            $table->integer('state');
            $table->boolean('belongs_to_complex');
        });

        Schema::create('cache', function (Blueprint $table) {
            $table->string('key');
            $table->string('value');
            $table->integer('expiration');
        });

        Schema::create('cache_locks', function (Blueprint $table) {
            $table->string('key');
            $table->string('owner');
            $table->integer('expiration');
        });

        Schema::create('car_parts_products', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('product_id');
            $table->string('brand')->nullable();
            $table->string('model')->nullable();
            $table->string('year')->nullable();
            $table->string('oem_code')->nullable();
            $table->string('compatibility')->nullable();
            $table->string('position')->nullable();
            $table->string('condition')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('car_part_product_id');
            $table->integer('products_id');
            $table->string('posicion')->nullable();
            $table->string('condicion')->nullable();
        });

        Schema::create('cash_day_closings', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->date('day');
            $table->bigInteger('cash_day_count_id')->nullable();
            $table->decimal('expected_amount');
            $table->decimal('counted_amount')->nullable();
            $table->decimal('difference')->nullable();
            $table->string('notes')->nullable();
            $table->json('snapshot');
            $table->bigInteger('closed_by')->nullable();
            $table->timestamp('closed_at');
            $table->boolean('generated');
        });

        Schema::create('cash_day_counts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->date('day');
            $table->decimal('expected_amount');
            $table->decimal('counted_amount');
            $table->string('notes')->nullable();
            $table->bigInteger('counted_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('cash_deposits', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('courier_id');
            $table->string('channel');
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('settlement_id')->nullable();
            $table->decimal('amount');
            $table->string('reference')->nullable();
            $table->string('idempotency_key')->nullable();
            $table->timestamp('deposited_at')->nullable();
            $table->string('receipt_path')->nullable();
            $table->string('status');
            $table->bigInteger('confirmed_by')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('domiciliary_id');
            $table->integer('busines_id')->nullable();
        });

        Schema::create('cash_movements', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('courier_id');
            $table->string('type');
            $table->decimal('amount');
            $table->bigInteger('sale_id')->nullable();
            $table->bigInteger('deposit_id')->nullable();
            $table->string('notes')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('payment_id')->nullable();
            $table->integer('domiciliary_id');
            $table->integer('order_id')->nullable();
        });

        Schema::create('cash_register_closures', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('cash_register_session_id');
            $table->decimal('expected_amount');
            $table->decimal('counted_amount');
            $table->string('notes')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('cash_register_movements', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('cash_register_session_id');
            $table->bigInteger('business_id');
            $table->bigInteger('payment_id')->nullable();
            $table->string('movement_type');
            $table->decimal('amount_delta');
            $table->string('event_key');
            $table->string('reason')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->bigInteger('refund_id')->nullable();
        });

        Schema::create('cash_register_sessions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('cash_register_id');
            $table->bigInteger('business_id');
            $table->bigInteger('opened_by');
            $table->bigInteger('closed_by')->nullable();
            $table->decimal('opening_amount');
            $table->timestamp('opened_at');
            $table->timestamp('closed_at')->nullable();
        });

        Schema::create('cash_registers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->string('code');
            $table->string('name');
            $table->boolean('is_active');
            $table->timestamp('created_at');
        });

        Schema::create('catalog_uploads', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('user_id')->nullable();
            $table->string('file_path');
            $table->string('original_filename')->nullable();
            $table->bigInteger('category_id')->nullable();
            $table->string('status');
            $table->bigInteger('row_count');
            $table->bigInteger('created_count');
            $table->bigInteger('updated_count');
            $table->bigInteger('rejected_count');
            $table->json('summary')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('catalog_upload_id');
            $table->integer('busines_id');
            $table->string('archivo');
            $table->string('nombre_original')->nullable();
            $table->integer('filas');
            $table->integer('creados');
            $table->integer('actualizados');
            $table->integer('rechazados');
        });

        Schema::create('categories', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('description')->nullable();
            $table->smallInteger('status');
            $table->bigInteger('business_category_id')->nullable();
            $table->integer('category_id');
            $table->integer('state');
        });

        Schema::create('category_business_categories', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('category_id');
            $table->bigInteger('business_category_id');
        });

        Schema::create('certificates', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name')->nullable();
            $table->string('secret_reference')->nullable();
        });

        Schema::create('chat_participants', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('chat_id');
            $table->bigInteger('user_id');
            $table->bigInteger('role_id');
            $table->timestamp('joined_at')->nullable();
            $table->bigInteger('last_read_message_id')->nullable();
            $table->bigInteger('last_delivered_message_id')->nullable();
            $table->integer('participant_id');
        });

        Schema::create('chat_quick_replies', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->string('body');
            $table->integer('position');
            $table->boolean('is_active');
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('updated_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('deleted_at')->nullable();
        });

        Schema::create('chat_reports', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('chat_id');
            $table->bigInteger('reported_by')->nullable();
            $table->bigInteger('reported_user_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->string('reason');
            $table->string('description')->nullable();
            $table->json('evidence')->nullable();
            $table->smallInteger('status');
            $table->bigInteger('reviewed_by')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->string('review_note')->nullable();
            $table->bigInteger('reopened_by')->nullable();
            $table->timestamp('reopened_at')->nullable();
            $table->integer('state');
        });

        Schema::create('chats', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('type');
            $table->bigInteger('business_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->integer('chat_id');
            $table->integer('busines_id')->nullable();
        });

        Schema::create('client_errors', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id')->nullable();
            $table->string('platform')->nullable();
            $table->string('app_version')->nullable();
            $table->string('screen')->nullable();
            $table->string('message');
            $table->string('stack_trace')->nullable();
            $table->timestamp('created_at');
            $table->string('status');
            $table->string('status_note')->nullable();
            $table->bigInteger('status_by')->nullable();
            $table->timestamp('status_at')->nullable();
        });

        Schema::create('complex_access_codes', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('domiciliary_id');
            $table->string('code');
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('complex_alert_sends', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->string('alert');
            $table->string('reference');
            $table->timestamp('sent_at');
        });

        Schema::create('complex_alert_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->string('alert');
            $table->boolean('is_on');
            $table->json('numbers');
            $table->time('sends_at');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_announcements', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('title');
            $table->string('body');
            $table->string('tower_code')->nullable();
            $table->boolean('is_important');
            $table->timestamp('ends_at')->nullable();
            $table->integer('recipients_count');
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('withdrawn_by')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('audience');
            $table->timestamp('edited_at')->nullable();
            $table->bigInteger('edited_by')->nullable();
        });

        Schema::create('complex_area_bookings', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_area_id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('status');
            $table->string('note')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->bigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
        });

        Schema::create('complex_areas', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('name');
            $table->integer('capacity')->nullable();
            $table->time('opens_at');
            $table->time('closes_at');
            $table->integer('slot_minutes');
            $table->string('rules')->nullable();
            $table->boolean('is_active');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->boolean('requires_approval');
            $table->json('weekdays');
        });

        Schema::create('complex_assemblies', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('title');
            $table->string('kind');
            $table->string('mode');
            $table->boolean('second_call');
            $table->timestamp('starts_at');
            $table->string('place')->nullable();
            $table->string('link')->nullable();
            $table->string('agenda');
            $table->string('status');
            $table->decimal('quorum_percent')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->string('cancel_reason')->nullable();
            $table->timestamp('minutes_published_at')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_assembly_proxies', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('assembly_id');
            $table->bigInteger('complex_unit_id');
            $table->bigInteger('granted_by')->nullable();
            $table->string('proxy_name');
            $table->string('proxy_document')->nullable();
            $table->bigInteger('proxy_user_id')->nullable();
            $table->string('status');
            $table->string('decision_note')->nullable();
            $table->bigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_assembly_questions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('assembly_id');
            $table->string('text');
            $table->string('kind');
            $table->json('options');
            $table->string('basis');
            $table->boolean('is_secret');
            $table->decimal('threshold');
            $table->string('threshold_of');
            $table->string('status');
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->json('result')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_assembly_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->decimal('quorum_percent');
            $table->smallInteger('proxies_per_person')->nullable();
            $table->smallInteger('notice_days');
            $table->boolean('debtors_vote');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_assembly_tallies', function (Blueprint $table) {
            $table->bigInteger('question_id');
            $table->smallInteger('option_index');
            $table->integer('votes');
            $table->decimal('weight');
        });

        Schema::create('complex_assembly_units', function (Blueprint $table) {
            $table->bigInteger('assembly_id');
            $table->bigInteger('complex_unit_id');
            $table->decimal('coefficient')->nullable();
            $table->boolean('may_vote');
            $table->boolean('will_attend')->nullable();
            $table->timestamp('present_at')->nullable();
            $table->timestamp('left_at')->nullable();
            $table->string('representative')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_assembly_votes', function (Blueprint $table) {
            $table->bigInteger('question_id');
            $table->bigInteger('complex_unit_id');
            $table->boolean('is_secret');
            $table->smallInteger('option_index')->nullable();
            $table->bigInteger('cast_by')->nullable();
            $table->boolean('from_office');
            $table->timestamp('voted_at');
        });

        Schema::create('complex_balance_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->boolean('tenants_can_see');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_balance_sheets', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->date('cutoff_date');
            $table->string('source');
            $table->boolean('is_current');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_balance_uploads', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('sheet_id')->nullable();
            $table->date('cutoff_date')->nullable();
            $table->boolean('adds_to_current');
            $table->string('file_name');
            $table->string('path')->nullable();
            $table->string('status');
            $table->integer('rows_ok');
            $table->integer('rows_bad');
            $table->json('errors');
            $table->string('message')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_balances', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sheet_id');
            $table->bigInteger('complex_unit_id');
            $table->string('concept');
            $table->date('period');
            $table->decimal('amount');
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_budgets', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->smallInteger('year');
            $table->bigInteger('category_id');
            $table->string('kind');
            $table->decimal('amount');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_case_messages', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('case_id');
            $table->bigInteger('user_id')->nullable();
            $table->boolean('from_admin');
            $table->string('body');
            $table->timestamp('created_at');
        });

        Schema::create('complex_cases', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->bigInteger('user_id')->nullable();
            $table->string('code');
            $table->string('type');
            $table->string('subject');
            $table->string('description');
            $table->string('status');
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_census_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->integer('max_cars');
            $table->integer('max_motorcycles');
            $table->integer('max_pets');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_censuses', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->string('tenure');
            $table->string('status');
            $table->bigInteger('submitted_by')->nullable();
            $table->timestamp('submitted_at');
            $table->bigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->string('review_note')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('owner_verified_at')->nullable();
        });

        Schema::create('complex_change_requests', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('requested_by')->nullable();
            $table->integer('towers_before')->nullable();
            $table->integer('apartments_before')->nullable();
            $table->integer('towers_count');
            $table->integer('apartments_per_tower');
            $table->string('note')->nullable();
            $table->bigInteger('support_request_id')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('applied_at')->nullable();
            $table->bigInteger('applied_by')->nullable();
        });

        Schema::create('complex_charge_runs', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('kind');
            $table->date('period');
            $table->string('status');
            $table->integer('units');
            $table->decimal('total');
            $table->string('note')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_charges', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->bigInteger('run_id')->nullable();
            $table->string('kind');
            $table->string('concept');
            $table->date('period');
            $table->decimal('amount');
            $table->date('charged_on');
            $table->timestamp('voided_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_coefficient_uploads', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('file_name');
            $table->string('path')->nullable();
            $table->string('status');
            $table->integer('rows_ok');
            $table->integer('rows_bad');
            $table->json('errors');
            $table->string('message')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_entries', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('kind');
            $table->bigInteger('courier_id')->nullable();
            $table->string('method');
            $table->string('visitor_name')->nullable();
            $table->string('visitor_document')->nullable();
            $table->string('visitor_phone')->nullable();
            $table->string('visitor_company')->nullable();
            $table->string('vehicle_plate')->nullable();
            $table->string('authorized_by')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('exited_at')->nullable();
            $table->bigInteger('exit_registered_by')->nullable();
            $table->bigInteger('registered_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('complex_unit_id')->nullable();
            $table->bigInteger('visit_registration_id')->nullable();
            $table->timestamp('vehicle_alerted_at')->nullable();
        });

        Schema::create('complex_entry_requests', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('visitor_name');
            $table->string('kind');
            $table->string('status');
            $table->integer('residents_notified');
            $table->bigInteger('requested_by')->nullable();
            $table->bigInteger('answered_by')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('complex_unit_id');
        });

        Schema::create('complex_entry_sales', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_entry_id');
            $table->bigInteger('sale_id');
            $table->timestamp('recovered_at')->nullable();
        });

        Schema::create('complex_fee_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->boolean('is_on');
            $table->string('mode');
            $table->decimal('month_total')->nullable();
            $table->decimal('equal_amount')->nullable();
            $table->string('concept');
            $table->smallInteger('charge_day');
            $table->date('first_period')->nullable();
            $table->boolean('late_on');
            $table->date('late_from')->nullable();
            $table->smallInteger('grace_days');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_fine_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->boolean('is_on');
            $table->smallInteger('answer_days');
            $table->smallInteger('appeal_days');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_fines', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('incident_id');
            $table->bigInteger('charge_id')->nullable();
            $table->string('status');
            $table->decimal('amount');
            $table->decimal('first_amount');
            $table->string('reason');
            $table->string('decided_by');
            $table->date('decided_on');
            $table->string('minutes');
            $table->timestamp('appeal_until');
            $table->timestamp('appealed_at')->nullable();
            $table->string('appeal_answer')->nullable();
            $table->string('appeal_minutes')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->string('void_reason')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_incident_messages', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('incident_id');
            $table->bigInteger('user_id')->nullable();
            $table->boolean('from_admin');
            $table->string('body');
            $table->timestamp('created_at');
        });

        Schema::create('complex_incidents', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->string('code');
            $table->string('category');
            $table->string('subject');
            $table->string('description');
            $table->timestamp('happened_at');
            $table->string('status');
            $table->string('resolution')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('answered_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->string('fine_rule')->nullable();
            $table->timestamp('fine_warned_at')->nullable();
            $table->timestamp('fine_answer_until')->nullable();
        });

        Schema::create('complex_late_rates', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->date('period');
            $table->decimal('rate');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_ledger_categories', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('kind');
            $table->string('name');
            $table->boolean('is_active');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_ledger_closings', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->date('month');
            $table->bigInteger('closed_by')->nullable();
            $table->timestamp('closed_at');
            $table->bigInteger('reopened_by')->nullable();
            $table->timestamp('reopened_at')->nullable();
        });

        Schema::create('complex_ledger_entries', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('kind');
            $table->bigInteger('category_id');
            $table->date('happened_on');
            $table->string('description');
            $table->string('supplier')->nullable();
            $table->decimal('amount');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->bigInteger('voided_by')->nullable();
            $table->string('void_reason')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_ledger_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->boolean('neighbours_see');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_modules', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('module');
            $table->boolean('is_enabled');
            $table->bigInteger('updated_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('complex_move_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->json('weekdays');
            $table->time('opens_at');
            $table->time('closes_at');
            $table->integer('slot_minutes');
            $table->boolean('requires_approval');
            $table->string('rules')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('max_at_once');
            $table->integer('max_per_unit');
        });

        Schema::create('complex_moves', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->string('direction');
            $table->timestamp('starts_at');
            $table->timestamp('ends_at');
            $table->string('plate')->nullable();
            $table->string('note')->nullable();
            $table->string('status');
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note')->nullable();
            $table->bigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_notice_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->time('sends_from');
            $table->time('sends_until');
            $table->smallInteger('vehicle_alert_hours');
            $table->time('vehicle_alert_from');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_packages', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->string('carrier')->nullable();
            $table->string('description')->nullable();
            $table->string('status');
            $table->integer('notified_count');
            $table->bigInteger('received_by')->nullable();
            $table->timestamp('received_at');
            $table->bigInteger('delivered_by')->nullable();
            $table->string('delivered_to')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('complex_payment_settings', function (Blueprint $table) {
            $table->bigInteger('complex_id');
            $table->string('bank')->nullable();
            $table->string('account_type')->nullable();
            $table->string('account_number')->nullable();
            $table->string('holder_name')->nullable();
            $table->string('holder_id')->nullable();
            $table->string('pay_key')->nullable();
            $table->string('pay_url')->nullable();
            $table->string('instructions')->nullable();
            $table->smallInteger('due_day')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_payments', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->decimal('amount');
            $table->date('paid_on');
            $table->string('method');
            $table->string('channel');
            $table->string('reference')->nullable();
            $table->string('note')->nullable();
            $table->string('status');
            $table->integer('receipt_number')->nullable();
            $table->string('decision_note')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('decided_by')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('voided_at')->nullable();
        });

        Schema::create('complex_pets', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('census_id');
            $table->string('type');
            $table->string('name');
            $table->string('breed')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_role_memberships', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('user_id');
            $table->bigInteger('role_id');
            $table->string('role_scope')->nullable();
            $table->boolean('is_active');
            $table->timestamp('created_at');
        });

        Schema::create('complex_scheduled_notices', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('title');
            $table->string('body');
            $table->string('audience');
            $table->string('tower_code')->nullable();
            $table->boolean('is_important');
            $table->string('frequency');
            $table->smallInteger('day_of_month');
            $table->smallInteger('lasts_days')->nullable();
            $table->timestamp('due_at');
            $table->timestamp('next_at');
            $table->date('ends_on')->nullable();
            $table->string('status');
            $table->timestamp('last_sent_at')->nullable();
            $table->string('last_note')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_shifts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('user_id');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_staff', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->bigInteger('complex_id');
            $table->string('role');
            $table->boolean('is_active');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->boolean('state');
        });

        Schema::create('complex_towers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->string('code');
            $table->string('name')->nullable();
            $table->boolean('is_active');
        });

        Schema::create('complex_unit_coefficients', function (Blueprint $table) {
            $table->bigInteger('complex_unit_id');
            $table->bigInteger('complex_id');
            $table->decimal('coefficient');
            $table->bigInteger('updated_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_unit_extras', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->string('concept');
            $table->decimal('amount');
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_unit_fees', function (Blueprint $table) {
            $table->bigInteger('complex_unit_id');
            $table->bigInteger('complex_id');
            $table->decimal('amount')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_unit_memberships', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_unit_id');
            $table->bigInteger('user_id');
            $table->string('role');
            $table->timestamp('started_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('confirmation_status');
            $table->bigInteger('reviewed_by')->nullable();
            $table->timestamp('reviewed_at')->nullable();
        });

        Schema::create('complex_units', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('tower_id');
            $table->string('unit_code');
            $table->boolean('is_active');
        });

        Schema::create('complex_vehicles', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('census_id');
            $table->bigInteger('complex_id');
            $table->string('type');
            $table->string('plate');
            $table->string('description')->nullable();
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_visit_invitations', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('complex_id');
            $table->bigInteger('complex_unit_id');
            $table->bigInteger('user_id');
            $table->string('title')->nullable();
            $table->date('visit_date');
            $table->string('code_hash');
            $table->string('code_encrypted');
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('complex_visit_registrations', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('invitation_id');
            $table->string('name')->nullable();
            $table->string('document')->nullable();
            $table->string('phone')->nullable();
            $table->string('vehicle')->nullable();
            $table->string('plate')->nullable();
            $table->string('policy_version');
            $table->timestamp('accepted_at');
            $table->timestamp('anonymized_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('countries', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('iso_code');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('coupons', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('code');
            $table->string('description')->nullable();
            $table->string('type');
            $table->decimal('value');
            $table->decimal('max_discount')->nullable();
            $table->decimal('min_order');
            $table->bigInteger('max_uses')->nullable();
            $table->bigInteger('max_uses_per_user')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('category_id')->nullable();
            $table->bigInteger('advertiser_id')->nullable();
            $table->date('starts_at');
            $table->date('ends_at');
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('state');
        });

        Schema::create('courier_bold_terminal', function (Blueprint $table) {
            $table->bigInteger('courier_id');
            $table->bigInteger('bold_terminal_id');
            $table->timestamp('created_at');
        });

        Schema::create('courier_documents', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('courier_id');
            $table->string('type');
            $table->string('number')->nullable();
            $table->date('issued_date')->nullable();
            $table->date('expiration_date')->nullable();
            $table->bigInteger('media_id')->nullable();
            $table->string('notes')->nullable();
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('domiciliary_id');
            $table->date('issued_at')->nullable();
            $table->date('expires_at')->nullable();
            $table->integer('state');
        });

        Schema::create('courier_location_history', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('courier_id');
            $table->bigInteger('sale_id')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('geolocation_id');
            $table->integer('domiciliary_id');
            $table->integer('orderSales_id')->nullable();
            $table->integer('state');
        });

        Schema::create('courier_reviews', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('courier_id');
            $table->bigInteger('buyer_id')->nullable();
            $table->decimal('qualification');
            $table->string('comment')->nullable();
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('sale_id')->nullable();
            $table->timestamp('hidden_at')->nullable();
            $table->bigInteger('hidden_by')->nullable();
            $table->string('hidden_reason')->nullable();
            $table->integer('reviews_id');
            $table->integer('domiciliary_id');
            $table->integer('state');
        });

        Schema::create('couriers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->boolean('is_available')->nullable();
            $table->string('document')->nullable();
            $table->bigInteger('contract_media_id')->nullable();
            $table->timestamp('contract_signed_at')->nullable();
            $table->string('contract_city')->nullable();
            $table->decimal('qualification');
            $table->smallInteger('status');
            $table->bigInteger('registered_by_business_id')->nullable();
            $table->integer('domiciliary_id');
            $table->boolean('available')->nullable();
            $table->integer('state');
            $table->bigInteger('registrado_por_negocio')->nullable();
        });

        Schema::create('customer_balance_movements', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('customer_balance_id');
            $table->string('type');
            $table->decimal('amount');
            $table->bigInteger('return_id')->nullable();
            $table->bigInteger('refund_id')->nullable();
            $table->bigInteger('sale_id')->nullable();
            $table->bigInteger('reverses_id')->nullable();
            $table->string('notes')->nullable();
            $table->string('event_key');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->bigInteger('payment_id')->nullable();
        });

        Schema::create('customer_balances', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('user_id');
            $table->timestamp('created_at');
        });

        Schema::create('daily_push_messages', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('slot_id');
            $table->string('title');
            $table->string('body');
            $table->boolean('is_active');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('daily_push_slots', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('code');
            $table->string('name');
            $table->time('send_time');
            $table->smallInteger('position');
            $table->boolean('is_active');
            $table->date('last_programmed_on')->nullable();
            $table->bigInteger('last_message_id')->nullable();
            $table->bigInteger('updated_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('delivery_assignments', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->bigInteger('business_id');
            $table->bigInteger('courier_id');
            $table->bigInteger('assigned_by')->nullable();
            $table->timestamp('assigned_at');
            $table->timestamp('ended_at')->nullable();
            $table->string('end_reason')->nullable();
        });

        Schema::create('delivery_credits', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->string('reason');
            $table->bigInteger('granted_sale_id')->nullable();
            $table->bigInteger('used_sale_id')->nullable();
            $table->timestamp('used_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->smallInteger('status');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('delivery_events', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('delivery_assignment_id');
            $table->string('event_type');
            $table->bigInteger('actor_id')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('delivery_issues', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->bigInteger('courier_id');
            $table->string('reason');
            $table->string('note')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->decimal('recognized_delivery_fee');
            $table->timestamp('return_received_at')->nullable();
            $table->bigInteger('received_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('handled_at')->nullable();
            $table->bigInteger('handled_by')->nullable();
            $table->string('handled_note')->nullable();
        });

        Schema::create('delivery_proofs', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('delivery_event_id');
            $table->bigInteger('media_file_id')->nullable();
            $table->string('proof_type');
            $table->bigInteger('verified_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('departments', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('dane_code')->nullable();
            $table->bigInteger('country_id');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('device_tokens', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->string('token');
            $table->string('platform');
            $table->string('app_version')->nullable();
            $table->string('device_name')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('fail_reason')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('document_types', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('code');
            $table->string('name_en');
            $table->string('name_es');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('uuid');
            $table->string('connection');
            $table->string('queue');
            $table->string('payload');
            $table->string('exception');
            $table->timestamp('failed_at');
        });

        Schema::create('featured_businesses', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->string('placement');
            $table->bigInteger('priority');
            $table->date('starts_at');
            $table->date('ends_at');
            $table->decimal('paid_amount');
            $table->bigInteger('impressions_count');
            $table->bigInteger('clicks_count');
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('state');
        });

        Schema::create('grocery_products', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('product_id');
            $table->string('brand')->nullable();
            $table->string('size')->nullable();
            $table->date('expiration_date')->nullable();
            $table->integer('grocery_product_id');
            $table->integer('products_id');
        });

        Schema::create('idempotency_keys', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->string('idempotency_key');
            $table->string('method');
            $table->string('path');
            $table->string('fingerprint');
            $table->integer('status_code')->nullable();
            $table->string('response_body')->nullable();
            $table->string('response_content_type')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('inventory_alerts_sent', function (Blueprint $table) {
            $table->bigInteger('business_product_id');
            $table->string('kind');
            $table->timestamp('sent_at');
        });

        Schema::create('inventory_batches', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_product_id');
            $table->string('lot_code');
            $table->date('manufactured_date')->nullable();
            $table->date('expiration_date')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('inventory_count_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('inventory_count_id');
            $table->bigInteger('business_id');
            $table->bigInteger('business_product_id');
            $table->decimal('expected_quantity');
            $table->decimal('counted_quantity');
            $table->string('notes')->nullable();
        });

        Schema::create('inventory_counts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->string('status');
            $table->bigInteger('counted_by')->nullable();
            $table->bigInteger('approved_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('expired_at')->nullable();
        });

        Schema::create('inventory_movements', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_product_id');
            $table->bigInteger('batch_id')->nullable();
            $table->bigInteger('reservation_id')->nullable();
            $table->string('movement_type');
            $table->decimal('quantity_delta');
            $table->decimal('unit_cost')->nullable();
            $table->string('event_key');
            $table->string('notes')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->bigInteger('sale_item_id')->nullable();
            $table->bigInteger('return_item_id')->nullable();
            $table->string('reason')->nullable();
        });

        Schema::create('inventory_reservations', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_product_id');
            $table->bigInteger('sale_id');
            $table->bigInteger('sale_item_id');
            $table->bigInteger('business_id');
            $table->bigInteger('product_id');
            $table->decimal('quantity');
            $table->string('status');
            $table->timestamp('expires_at');
            $table->timestamp('created_at');
            $table->bigInteger('batch_id')->nullable();
        });

        Schema::create('inventory_stocks', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_product_id');
            $table->decimal('on_hand');
            $table->decimal('reserved');
            $table->timestamp('updated_at');
            $table->string('unit_code');
        });

        Schema::create('inventory_transfer_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('transfer_id');
            $table->bigInteger('product_id');
            $table->decimal('quantity');
            $table->decimal('unit_cost')->nullable();
            $table->decimal('received_quantity')->nullable();
        });

        Schema::create('inventory_transfers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('from_business_id');
            $table->bigInteger('to_business_id');
            $table->string('status');
            $table->string('notes')->nullable();
            $table->string('client_key')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('received_by')->nullable();
            $table->bigInteger('cancelled_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
        });

        Schema::create('invoices', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('buyer_id')->nullable();
            $table->bigInteger('payment_id')->nullable();
            $table->string('payment_provider')->nullable();
            $table->string('payment_reference')->nullable();
            $table->string('invoice_number');
            $table->timestamp('invoice_date')->nullable();
            $table->decimal('subtotal')->nullable();
            $table->decimal('discount')->nullable();
            $table->decimal('delivery_fee');
            $table->decimal('courier_fee');
            $table->decimal('iva')->nullable();
            $table->decimal('total')->nullable();
            $table->string('currency');
            $table->json('snapshot')->nullable();
            $table->smallInteger('status');
            $table->string('void_reason')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->bigInteger('voided_by')->nullable();
            $table->string('notes')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('invoice_id');
            $table->integer('orderSales_id')->nullable();
            $table->integer('busines_id')->nullable();
            $table->integer('payments_id')->nullable();
            $table->decimal('descuento')->nullable();
            $table->decimal('domicilio');
            $table->decimal('domiciliary_fee');
            $table->integer('state');
        });

        Schema::create('job_batches', function (Blueprint $table) {
            $table->string('id');
            $table->string('name');
            $table->integer('total_jobs');
            $table->integer('pending_jobs');
            $table->integer('failed_jobs');
            $table->string('failed_job_ids');
            $table->string('options')->nullable();
            $table->integer('cancelled_at')->nullable();
            $table->integer('created_at');
            $table->integer('finished_at')->nullable();
        });

        Schema::create('jobs', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('queue');
            $table->string('payload');
            $table->smallInteger('attempts');
            $table->bigInteger('reserved_at')->nullable();
            $table->bigInteger('available_at');
            $table->bigInteger('created_at');
        });

        Schema::create('landing_requests', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('code');
            $table->string('type');
            $table->string('origin')->nullable();
            $table->string('page')->nullable();
            $table->string('name')->nullable();
            $table->string('contact')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('neighborhood')->nullable();
            $table->string('message')->nullable();
            $table->json('payload')->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name')->nullable();
            $table->string('attachment_mime')->nullable();
            $table->smallInteger('status');
            $table->bigInteger('assigned_to')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('handled_at')->nullable();
            $table->string('resolution')->nullable();
            $table->string('policy_version')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('ip')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('state');
        });

        Schema::create('ledger_accounts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('code');
            $table->string('name');
            $table->string('account_type');
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('courier_id')->nullable();
            $table->string('currency');
            $table->boolean('is_active');
            $table->timestamp('created_at');
        });

        Schema::create('ledger_entries', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('ledger_transaction_id');
            $table->bigInteger('ledger_account_id');
            $table->string('currency');
            $table->decimal('debit');
            $table->decimal('credit');
            $table->string('notes')->nullable();
        });

        Schema::create('ledger_transactions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('event_key');
            $table->string('description');
            $table->string('currency');
            $table->string('status');
            $table->bigInteger('sale_id')->nullable();
            $table->bigInteger('payment_id')->nullable();
            $table->bigInteger('refund_id')->nullable();
            $table->bigInteger('settlement_id')->nullable();
            $table->bigInteger('reversal_of_id')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('posted_at')->nullable();
        });

        Schema::create('media_files', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('entity_type');
            $table->bigInteger('entity_id');
            $table->string('type');
            $table->string('object_key');
            $table->string('original_name')->nullable();
            $table->string('mime_type')->nullable();
            $table->bigInteger('size_bytes')->nullable();
            $table->boolean('is_primary');
            $table->bigInteger('uploaded_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('chat_id');
            $table->bigInteger('user_id');
            $table->bigInteger('role_id');
            $table->string('content');
            $table->timestamp('created_at')->nullable();
            $table->uuid('client_key')->nullable();
            $table->bigInteger('reply_to_message_id')->nullable();
            $table->integer('message_id');
        });

        Schema::create('migrations', function (Blueprint $table) {
            $table->integer('id');
            $table->string('migration');
            $table->integer('batch');
        });

        Schema::create('monthly_expenses', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('expense_id');
            $table->string('period');
            $table->decimal('amount');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('gasto_id');
            $table->string('periodo');
            $table->decimal('monto');
        });

        Schema::create('municipalities', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('dane_code')->nullable();
            $table->bigInteger('department_id');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('notifications', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->string('type')->nullable();
            $table->string('message')->nullable();
            $table->json('data')->nullable();
            $table->boolean('is_read')->nullable();
            $table->timestamp('notified_at')->nullable();
            $table->smallInteger('status');
            $table->timestamp('attended_at')->nullable();
            $table->string('attended_as')->nullable();
            $table->integer('notification_id');
            $table->string('tipo')->nullable();
            $table->json('datos')->nullable();
            $table->boolean('read')->nullable();
            $table->timestamp('date')->nullable();
            $table->integer('state');
        });

        Schema::create('organization_memberships', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('organization_id');
            $table->bigInteger('user_id');
            $table->boolean('is_active');
            $table->timestamp('created_at');
            $table->bigInteger('role_id');
            $table->string('role_scope')->nullable();
        });

        Schema::create('organizations', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('legal_name');
            $table->string('tax_id')->nullable();
            $table->bigInteger('country_id');
            $table->boolean('is_active');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('owners', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->bigInteger('document_type_id')->nullable();
            $table->string('document_number')->nullable();
            $table->date('birth_date')->nullable();
            $table->string('contact_secondary')->nullable();
            $table->string('notes')->nullable();
            $table->smallInteger('status');
            $table->string('profile_photo')->nullable();
            $table->integer('owner_id');
            $table->integer('state');
            $table->date('birthdate')->nullable();
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email');
            $table->string('token');
            $table->timestamp('created_at');
        });

        Schema::create('payment_events', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('provider');
            $table->string('notification_id');
            $table->string('event_type');
            $table->string('reference_id');
            $table->json('payload');
            $table->timestamp('received_at');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('processed_at')->nullable();
            $table->string('processing_error')->nullable();
            $table->bigInteger('payment_intent_id')->nullable();
        });

        Schema::create('payment_forms', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->smallInteger('status');
            $table->string('code');
            $table->integer('forms_id');
            $table->integer('state');
        });

        Schema::create('payment_intents', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->string('provider');
            $table->decimal('amount');
            $table->string('currency');
            $table->string('status');
            $table->json('payload')->nullable();
            $table->json('response')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->string('provider_reference');
            $table->integer('orderSales_id');
            $table->string('bold_reference_id');
        });

        Schema::create('payment_method_forms', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('payment_method_id');
            $table->bigInteger('payment_form_id');
        });

        Schema::create('payment_methods', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->smallInteger('status');
            $table->string('code');
            $table->boolean('only_testers');
            $table->integer('methods_id');
            $table->integer('state');
        });

        Schema::create('payment_refunds', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('payment_id');
            $table->decimal('amount');
            $table->string('status');
            $table->string('provider_refund_id')->nullable();
            $table->string('idempotency_key');
            $table->string('reason');
            $table->bigInteger('requested_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->bigInteger('return_id')->nullable();
        });

        Schema::create('payment_test_accounts', function (Blueprint $table) {
            $table->bigInteger('user_id');
            $table->bigInteger('added_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('payment_transactions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('payment_intent_id');
            $table->string('provider_transaction_id')->nullable();
            $table->string('method');
            $table->string('status');
            $table->decimal('amount');
            $table->json('response')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->string('currency');
            $table->bigInteger('sale_id');
        });

        Schema::create('payments', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->bigInteger('business_id');
            $table->bigInteger('payment_method_id');
            $table->bigInteger('payment_form_id')->nullable();
            $table->bigInteger('payment_intent_id')->nullable();
            $table->bigInteger('payment_transaction_id')->nullable();
            $table->string('provider')->nullable();
            $table->string('provider_payment_id')->nullable();
            $table->decimal('amount');
            $table->string('currency');
            $table->string('status');
            $table->string('idempotency_key');
            $table->timestamp('paid_at')->nullable();
            $table->decimal('gateway_fee');
            $table->decimal('cash_tendered')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('payments_id');
            $table->integer('orderSales_id');
            $table->integer('methods_id');
            $table->integer('forms_id')->nullable();
        });

        Schema::create('payouts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('settlement_id');
            $table->decimal('amount');
            $table->string('currency');
            $table->string('status');
            $table->string('provider');
            $table->string('provider_reference')->nullable();
            $table->string('idempotency_key');
            $table->timestamp('created_at');
            $table->timestamp('paid_at')->nullable();
        });

        Schema::create('permissions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('personal_access_tokens', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('tokenable_type');
            $table->bigInteger('tokenable_id');
            $table->string('name');
            $table->string('token');
            $table->string('abilities')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->string('ip')->nullable();
            $table->string('user_agent')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('pharmacy_products', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('product_id');
            $table->string('active_ingredient')->nullable();
            $table->string('dosage')->nullable();
            $table->string('content')->nullable();
            $table->string('presentation')->nullable();
            $table->string('invima_registration')->nullable();
            $table->boolean('requires_prescription');
            $table->date('expiration_date')->nullable();
            $table->integer('pharmacy_product_id');
            $table->integer('products_id');
            $table->string('registro_invima')->nullable();
            $table->boolean('requiere_formula');
        });

        Schema::create('platform_settings', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('key');
            $table->string('value')->nullable();
            $table->bigInteger('updated_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('preorder_events', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('preorder_id');
            $table->bigInteger('user_id')->nullable();
            $table->string('action');
            $table->json('before_data')->nullable();
            $table->json('after_data')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('preorder_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('preorder_id');
            $table->bigInteger('product_id')->nullable();
            $table->string('product_name');
            $table->decimal('quantity');
            $table->decimal('unit_price');
            $table->string('requested_by_unit')->nullable();
            $table->decimal('agreed_amount')->nullable();
            $table->integer('position')->nullable();
            $table->timestamp('removed_at')->nullable();
            $table->bigInteger('removed_by')->nullable();
            $table->timestamp('weighed_at')->nullable();
            $table->bigInteger('weighed_by')->nullable();
            $table->decimal('weighed_qty')->nullable();
        });

        Schema::create('preorders', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('chat_id');
            $table->bigInteger('message_id')->nullable();
            $table->bigInteger('business_id');
            $table->bigInteger('buyer_user_id');
            $table->bigInteger('created_by');
            $table->string('origin');
            $table->string('status');
            $table->boolean('is_adjusted');
            $table->bigInteger('sale_id')->nullable();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
        });

        Schema::create('product_aliases', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('product_id');
            $table->string('alias');
            $table->bigInteger('business_id')->nullable();
            $table->string('source');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('alias_id');
            $table->integer('products_id');
            $table->integer('busines_id')->nullable();
        });

        Schema::create('product_groups', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('brand')->nullable();
            $table->bigInteger('category_id')->nullable();
            $table->string('image')->nullable();
            $table->string('description')->nullable();
            $table->string('source');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('group_id');
        });

        Schema::create('product_price_history', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_product_id');
            $table->decimal('old_price');
            $table->decimal('new_price');
            $table->string('currency');
            $table->bigInteger('changed_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('products', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('group_id')->nullable();
            $table->string('name');
            $table->string('barcode')->nullable();
            $table->string('variant')->nullable();
            $table->string('content')->nullable();
            $table->string('presentation')->nullable();
            $table->boolean('requires_refrigeration');
            $table->string('description')->nullable();
            $table->string('brand')->nullable();
            $table->bigInteger('category_id')->nullable();
            $table->string('image')->nullable();
            $table->smallInteger('status');
            $table->string('source');
            $table->bigInteger('owner_business_id')->nullable();
            $table->boolean('is_in_global_catalog');
            $table->timestamp('reviewed_at')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('products_id');
            $table->integer('state');
            $table->string('variante')->nullable();
            $table->boolean('requiere_frio');
            $table->integer('busines_id_propietario')->nullable();
            $table->boolean('en_catalogo_general');
            $table->timestamp('revisado_at')->nullable();
        });

        Schema::create('promoter_downloads', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('promoter_id');
            $table->bigInteger('user_id')->nullable();
            $table->integer('amount');
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('via');
            $table->bigInteger('prospect_id')->nullable();
            $table->bigInteger('payout_id')->nullable();
        });

        Schema::create('promoter_payouts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('promoter_id');
            $table->date('period_from');
            $table->date('period_to');
            $table->integer('downloads_count');
            $table->integer('total');
            $table->string('status');
            $table->string('document_type')->nullable();
            $table->string('document_number')->nullable();
            $table->string('payout_method')->nullable();
            $table->string('payout_bank')->nullable();
            $table->string('payout_account_type')->nullable();
            $table->string('payout_account')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->bigInteger('paid_by')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->string('payment_reference')->nullable();
            $table->bigInteger('cancelled_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
        });

        Schema::create('promoters', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('code');
            $table->smallInteger('status');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->string('document_type')->nullable();
            $table->string('document_number')->nullable();
            $table->string('payout_method')->nullable();
            $table->string('payout_bank')->nullable();
            $table->string('payout_account_type')->nullable();
            $table->string('payout_account')->nullable();
            $table->timestamp('data_consent_at')->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->integer('monthly_goal')->nullable();
        });

        Schema::create('promotion_products', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('promotion_id');
            $table->bigInteger('product_id');
        });

        Schema::create('promotions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->string('promotion_code')->nullable();
            $table->string('description')->nullable();
            $table->string('type');
            $table->decimal('percentage_discount')->nullable();
            $table->smallInteger('buy_quantity')->nullable();
            $table->smallInteger('pay_quantity')->nullable();
            $table->timestamp('start_date')->nullable();
            $table->timestamp('end_date')->nullable();
            $table->bigInteger('max_uses')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->bigInteger('recipients_count');
            $table->bigInteger('created_by')->nullable();
            $table->smallInteger('status')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('category_id')->nullable();
            $table->integer('promotion_id');
            $table->integer('busines_id');
            $table->string('code_promotions')->nullable();
            $table->integer('max_usos')->nullable();
            $table->integer('state')->nullable();
            $table->string('tipo');
            $table->integer('lleva')->nullable();
            $table->integer('paga')->nullable();
        });

        Schema::create('prospect_events', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('prospect_id');
            $table->string('type');
            $table->string('from_stage')->nullable();
            $table->string('to_stage')->nullable();
            $table->string('note')->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('prospects', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('kind');
            $table->string('source');
            $table->string('stage');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('phone_raw')->nullable();
            $table->string('email')->nullable();
            $table->bigInteger('complex_id')->nullable();
            $table->string('tower_unit')->nullable();
            $table->string('business_name')->nullable();
            $table->string('neighborhood')->nullable();
            $table->bigInteger('municipality_id')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->string('notes')->nullable();
            $table->bigInteger('promoter_id')->nullable();
            $table->bigInteger('captured_by')->nullable();
            $table->bigInteger('assigned_to')->nullable();
            $table->timestamp('captured_at');
            $table->timestamp('data_consent_at');
            $table->bigInteger('converted_user_id')->nullable();
            $table->timestamp('registered_at')->nullable();
            $table->timestamp('first_purchase_at')->nullable();
            $table->bigInteger('converted_business_id')->nullable();
            $table->bigInteger('converted_complex_id')->nullable();
            $table->bigInteger('landing_request_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('updated_at')->nullable();
            $table->date('next_contact_at')->nullable();
            $table->string('next_contact_note')->nullable();
        });

        Schema::create('purchase_order_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('purchase_order_id');
            $table->bigInteger('product_id');
            $table->decimal('quantity');
            $table->decimal('purchase_price');
        });

        Schema::create('purchase_orders', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('supplier_id');
            $table->bigInteger('payment_method_id')->nullable();
            $table->bigInteger('payment_form_id')->nullable();
            $table->timestamp('purchase_date')->nullable();
            $table->decimal('total')->nullable();
            $table->bigInteger('business_id');
            $table->string('status');
            $table->string('notes')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('purchase_receipt_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('purchase_receipt_id');
            $table->bigInteger('purchase_order_id');
            $table->bigInteger('purchase_order_item_id');
            $table->decimal('quantity');
            $table->bigInteger('inventory_movement_id');
        });

        Schema::create('purchase_receipts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('purchase_order_id');
            $table->bigInteger('business_id');
            $table->bigInteger('received_by')->nullable();
            $table->timestamp('received_at');
            $table->string('reference');
        });

        Schema::create('push_campaigns', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('title');
            $table->string('body');
            $table->string('link_type');
            $table->string('link_value')->nullable();
            $table->json('segment')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->bigInteger('recipients_count');
            $table->bigInteger('devices_count')->nullable();
            $table->bigInteger('delivered_count')->nullable();
            $table->bigInteger('failed_count')->nullable();
            $table->smallInteger('status');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('edited_at')->nullable();
            $table->bigInteger('edited_by')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->bigInteger('withdrawn_by')->nullable();
            $table->integer('state');
        });

        Schema::create('reasons', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('reason_name')->nullable();
        });

        Schema::create('reconciliation_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('reconciliation_id');
            $table->bigInteger('payment_id')->nullable();
            $table->bigInteger('payout_id')->nullable();
            $table->bigInteger('refund_id')->nullable();
            $table->string('external_reference');
            $table->decimal('expected_amount')->nullable();
            $table->decimal('actual_amount')->nullable();
            $table->string('status');
            $table->string('notes')->nullable();
            $table->string('kind')->nullable();
            $table->bigInteger('resolved_by')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution_note')->nullable();
        });

        Schema::create('reconciliations', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('provider');
            $table->date('period_start');
            $table->date('period_end');
            $table->string('currency');
            $table->string('status');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('closed_at')->nullable();
        });

        Schema::create('referral_codes', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->string('code');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('referrals', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('referrer_user_id');
            $table->bigInteger('referred_user_id');
            $table->string('code');
            $table->smallInteger('status');
            $table->bigInteger('qualified_sale_id')->nullable();
            $table->timestamp('created_at')->nullable();
            $table->timestamp('qualified_at')->nullable();
        });

        Schema::create('residential_complexes', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('photo')->nullable();
            $table->string('address')->nullable();
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('admin_name')->nullable();
            $table->string('tax_id')->nullable();
            $table->string('gate_notes')->nullable();
            $table->boolean('requires_authorization');
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->bigInteger('municipality_id')->nullable();
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->smallInteger('inside_alert_hours')->nullable();
            $table->smallInteger('towers_count')->nullable();
            $table->smallInteger('apartments_per_tower')->nullable();
            $table->integer('people_count');
            $table->smallInteger('courier_alert_minutes')->nullable();
            $table->integer('complex_id');
            $table->integer('state');
            $table->string('nit')->nullable();
            $table->boolean('require_authorization');
            $table->integer('horas_alerta_adentro')->nullable();
            $table->integer('minutos_alerta_domiciliario')->nullable();
        });

        Schema::create('resolutions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id')->nullable();
            $table->timestamp('valid_from')->nullable();
            $table->timestamp('valid_until')->nullable();
            $table->integer('resolution_number')->nullable();
            $table->bigInteger('number_end')->nullable();
            $table->bigInteger('number_start')->nullable();
            $table->bigInteger('certificate_id')->nullable();
        });

        Schema::create('restaurant_products', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('product_id');
            $table->string('food_type')->nullable();
            $table->string('portion_size')->nullable();
            $table->integer('preparation_minutes')->nullable();
            $table->string('side_dishes')->nullable();
            $table->boolean('is_vegetarian');
            $table->boolean('is_vegan');
            $table->boolean('is_gluten_free');
            $table->string('allergens')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('restaurant_product_id');
            $table->integer('products_id');
            $table->integer('minutos_preparacion')->nullable();
            $table->string('acompanamientos')->nullable();
            $table->boolean('es_vegetariano');
        });

        Schema::create('return_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('return_id');
            $table->bigInteger('sale_id');
            $table->bigInteger('sale_item_id');
            $table->decimal('quantity');
            $table->decimal('restock_quantity');
            $table->timestamp('created_at');
        });

        Schema::create('returns', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->bigInteger('reason_id')->nullable();
            $table->string('status');
            $table->bigInteger('requested_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('resolved_at')->nullable();
            $table->bigInteger('business_id');
            $table->string('reason')->nullable();
            $table->string('cause');
            $table->string('notes')->nullable();
            $table->string('destination')->nullable();
            $table->decimal('amount');
            $table->decimal('store_amount');
            $table->decimal('platform_fee_back');
            $table->decimal('gateway_fee');
            $table->string('gateway_fee_payer')->nullable();
            $table->decimal('paid_by_store');
            $table->decimal('settlement_adjustment');
            $table->decimal('damaged_cost');
            $table->bigInteger('settlement_id')->nullable();
        });

        Schema::create('role_permissions', function (Blueprint $table) {
            $table->bigInteger('role_id');
            $table->bigInteger('permission_id');
        });

        Schema::create('roles', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('scope');
            $table->timestamp('created_at');
        });

        Schema::create('safety_incidents', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('courier_id')->nullable();
            $table->bigInteger('sale_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->timestamp('occurred_at');
            $table->string('type');
            $table->string('severity');
            $table->boolean('had_injuries');
            $table->integer('days_off');
            $table->string('location')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->string('description');
            $table->string('actions')->nullable();
            $table->smallInteger('status');
            $table->timestamp('closed_at')->nullable();
            $table->bigInteger('reported_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->boolean('is_sos');
            $table->timestamp('attended_at')->nullable();
            $table->bigInteger('attended_by')->nullable();
            $table->integer('domiciliary_id')->nullable();
            $table->integer('order_id')->nullable();
            $table->integer('state');
        });

        Schema::create('sale_addresses', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->string('address_line');
            $table->string('municipality_name')->nullable();
            $table->string('complex_name')->nullable();
            $table->string('tower')->nullable();
            $table->string('apartment')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->string('recipient_name')->nullable();
            $table->string('recipient_phone')->nullable();
            $table->timestamp('created_at');
            $table->bigInteger('user_address_id')->nullable();
        });

        Schema::create('sale_discounts', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->bigInteger('business_id');
            $table->bigInteger('coupon_id')->nullable();
            $table->bigInteger('promotion_id')->nullable();
            $table->string('type');
            $table->decimal('amount');
            $table->string('funding_source');
            $table->string('reason')->nullable();
            $table->bigInteger('approved_by')->nullable();
            $table->timestamp('created_at');
            $table->bigInteger('advertiser_id')->nullable();
        });

        Schema::create('sale_exchanges', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('sale_id');
            $table->bigInteger('sale_item_id');
            $table->decimal('quantity');
            $table->string('mode');
            $table->bigInteger('return_id')->nullable();
            $table->bigInteger('new_sale_id')->nullable();
            $table->bigInteger('inventory_movement_id')->nullable();
            $table->decimal('difference');
            $table->decimal('damaged_cost');
            $table->string('notes')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('sale_fulfillments', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->bigInteger('business_id');
            $table->string('type');
            $table->string('status');
            $table->timestamp('scheduled_at')->nullable();
            $table->integer('promised_minutes')->nullable();
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('dispatched_at')->nullable();
            $table->timestamp('arrived_at')->nullable();
            $table->timestamp('fulfilled_at')->nullable();
            $table->string('route_polyline')->nullable();
            $table->timestamp('route_traced_at')->nullable();
            $table->string('delivery_pin_hash')->nullable();
            $table->smallInteger('pin_attempts');
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('reminded_15_at')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('sale_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->bigInteger('business_id');
            $table->bigInteger('business_product_id');
            $table->bigInteger('product_id');
            $table->string('product_name');
            $table->string('product_sku')->nullable();
            $table->string('sale_unit');
            $table->decimal('quantity');
            $table->decimal('requested_quantity')->nullable();
            $table->string('requested_by_unit')->nullable();
            $table->decimal('unit_price');
            $table->decimal('unit_cost')->nullable();
            $table->timestamp('weighed_at')->nullable();
            $table->bigInteger('weighed_by')->nullable();
            $table->decimal('line_total')->nullable();
            $table->integer('orderDet_id');
            $table->integer('orderSales_id');
        });

        Schema::create('sale_status_history', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('sale_id');
            $table->string('previous_status')->nullable();
            $table->string('status');
            $table->string('reason')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('sales', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('buyer_id')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->string('channel');
            $table->string('fulfillment_type');
            $table->string('status');
            $table->string('currency');
            $table->decimal('subtotal');
            $table->decimal('delivery_fee');
            $table->decimal('discount');
            $table->decimal('tax_total');
            $table->decimal('total')->nullable();
            $table->decimal('courier_fee');
            $table->decimal('platform_fee');
            $table->decimal('delivery_subsidy');
            $table->bigInteger('cash_register_session_id')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->bigInteger('cancelled_by')->nullable();
            $table->bigInteger('complex_id')->nullable();
            $table->decimal('complex_fee');
            $table->boolean('same_complex_delivery');
            $table->bigInteger('accepted_by')->nullable();
            $table->boolean('is_employee_purchase');
            $table->integer('orderSales_id');
            $table->integer('busines_id');
            $table->decimal('domicilio');
            $table->decimal('domiciliary_fee');
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id');
            $table->bigInteger('user_id')->nullable();
            $table->string('ip_address')->nullable();
            $table->string('user_agent')->nullable();
            $table->string('payload');
            $table->integer('last_activity');
        });

        Schema::create('settlement_adjustments', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('settlement_id');
            $table->decimal('amount');
            $table->string('reason');
            $table->bigInteger('created_by');
            $table->timestamp('created_at');
            $table->timestamp('voided_at')->nullable();
            $table->bigInteger('voided_by')->nullable();
            $table->bigInteger('return_id')->nullable();
        });

        Schema::create('settlement_items', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('settlement_id');
            $table->bigInteger('sale_id');
            $table->decimal('gross');
            $table->decimal('delivery_fee');
            $table->decimal('discount');
            $table->decimal('credit');
            $table->decimal('net');
            $table->string('settlement_type');
            $table->decimal('returned');
            $table->integer('order_id');
        });

        Schema::create('settlements', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('type');
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('courier_id')->nullable();
            $table->date('period_start');
            $table->date('period_end');
            $table->decimal('gross');
            $table->decimal('delivery_fees');
            $table->decimal('discounts');
            $table->decimal('platform_fee');
            $table->decimal('credit_sales');
            $table->decimal('carried_in');
            $table->bigInteger('carried_from_id')->nullable();
            $table->decimal('net_payable');
            $table->string('status');
            $table->timestamp('approved_at')->nullable();
            $table->string('notes')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->string('currency');
            $table->decimal('cash_balance')->nullable();
            $table->decimal('cash_charged')->nullable();
            $table->decimal('returns_total');
        });

        Schema::create('stock_waitlist', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_product_id');
            $table->bigInteger('user_id');
            $table->timestamp('created_at');
            $table->timestamp('notified_at')->nullable();
        });

        Schema::create('store_credit_movements', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('store_credit_id');
            $table->string('type');
            $table->decimal('amount');
            $table->bigInteger('sale_id')->nullable();
            $table->string('notes')->nullable();
            $table->bigInteger('receipt_media_id')->nullable();
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->bigInteger('payment_id')->nullable();
            $table->bigInteger('refund_id')->nullable();
            $table->string('paid_with')->nullable();
            $table->bigInteger('payment_method_id')->nullable();
            $table->integer('order_id')->nullable();
            $table->integer('comprobante_media_id')->nullable();
        });

        Schema::create('store_credits', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('business_id');
            $table->bigInteger('user_id');
            $table->decimal('credit_limit');
            $table->bigInteger('created_by')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('busines_id');
        });

        Schema::create('suppliers', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('phone')->nullable();
            $table->string('email')->nullable();
            $table->string('address')->nullable();
            $table->smallInteger('status')->nullable();
            $table->string('notes')->nullable();
        });

        Schema::create('support_request_notes', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('support_request_id');
            $table->bigInteger('user_id')->nullable();
            $table->string('note');
            $table->boolean('is_internal');
            $table->timestamp('created_at');
            $table->integer('pqrs_id');
        });

        Schema::create('support_requests', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('code');
            $table->string('type');
            $table->string('channel');
            $table->string('priority');
            $table->bigInteger('user_id')->nullable();
            $table->bigInteger('sale_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('courier_id')->nullable();
            $table->string('contact_name')->nullable();
            $table->string('contact_email')->nullable();
            $table->string('contact_phone')->nullable();
            $table->string('subject');
            $table->string('description');
            $table->smallInteger('status');
            $table->bigInteger('assigned_to')->nullable();
            $table->timestamp('due_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->string('resolution')->nullable();
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->integer('order_id')->nullable();
            $table->integer('domiciliary_id')->nullable();
            $table->integer('state');
        });

        Schema::create('unmatched_capture_resolutions', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('payment_intent_id');
            $table->bigInteger('payment_event_id');
            $table->string('action');
            $table->decimal('amount');
            $table->string('provider_transaction_id')->nullable();
            $table->string('refund_status')->nullable();
            $table->string('provider_refund_id')->nullable();
            $table->bigInteger('assigned_payment_id')->nullable();
            $table->string('note')->nullable();
            $table->bigInteger('resolved_by');
            $table->timestamp('resolved_at');
        });

        Schema::create('user_addresses', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->string('address');
            $table->string('street')->nullable();
            $table->bigInteger('complex_id')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->bigInteger('alias_id')->nullable();
            $table->smallInteger('status');
            $table->bigInteger('municipality_id')->nullable();
            $table->string('name')->nullable();
            $table->bigInteger('complex_unit_id')->nullable();
            $table->boolean('is_primary');
            $table->integer('address_id');
            $table->integer('state');
            $table->string('nombre')->nullable();
        });

        Schema::create('user_reviews', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->bigInteger('courier_id')->nullable();
            $table->decimal('qualification');
            $table->string('comment')->nullable();
            $table->smallInteger('status')->nullable();
            $table->integer('reviews_id');
            $table->integer('domiciliary_id')->nullable();
            $table->integer('state')->nullable();
        });

        Schema::create('user_roles', function (Blueprint $table) {
            $table->bigInteger('user_id');
            $table->bigInteger('role_id');
            $table->string('role_scope')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('users', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->string('name');
            $table->string('email');
            $table->timestamp('email_verified_at')->nullable();
            $table->bigInteger('email_verified_by')->nullable();
            $table->timestamp('email_verification_expires_at')->nullable();
            $table->string('password')->nullable();
            $table->string('two_factor_secret')->nullable();
            $table->string('two_factor_recovery_codes')->nullable();
            $table->timestamp('two_factor_confirmed_at')->nullable();
            $table->string('remember_token')->nullable();
            $table->string('phone')->nullable();
            $table->string('address')->nullable();
            $table->bigInteger('area_id')->nullable();
            $table->decimal('qualification');
            $table->smallInteger('status');
            $table->timestamp('created_at');
            $table->timestamp('updated_at');
            $table->timestamp('policy_accepted_at')->nullable();
            $table->string('policy_version')->nullable();
            $table->string('policy_ip')->nullable();
            $table->boolean('must_change_password');
            $table->timestamp('deleted_at')->nullable();
            $table->string('email_verification_token_hash')->nullable();
        });

        Schema::create('v_cash_session_balances', function (Blueprint $table) {
            $table->bigInteger('session_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('cash_register_id')->nullable();
            $table->timestamp('opened_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->decimal('expected_amount')->nullable();
            $table->decimal('counted_amount')->nullable();
            $table->decimal('difference')->nullable();
        });

        Schema::create('v_complex_active_residents', function (Blueprint $table) {
            $table->bigInteger('complex_id')->nullable();
            $table->bigInteger('complex_unit_id')->nullable();
            $table->string('tower_code')->nullable();
            $table->string('unit_code')->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->string('role')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->string('confirmation_status')->nullable();
        });

        Schema::create('v_coupon_usage', function (Blueprint $table) {
            $table->bigInteger('coupon_id')->nullable();
            $table->string('code')->nullable();
            $table->bigInteger('max_uses')->nullable();
            $table->bigInteger('reserved_or_used')->nullable();
        });

        Schema::create('v_courier_cash_balances', function (Blueprint $table) {
            $table->bigInteger('courier_id')->nullable();
            $table->decimal('balance')->nullable();
        });

        Schema::create('v_courier_current_locations', function (Blueprint $table) {
            $table->bigInteger('courier_id')->nullable();
            $table->bigInteger('sale_id')->nullable();
            $table->decimal('latitude')->nullable();
            $table->decimal('longitude')->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('v_customer_balances', function (Blueprint $table) {
            $table->bigInteger('customer_balance_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->decimal('balance')->nullable();
        });

        Schema::create('v_inventory_availability', function (Blueprint $table) {
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('product_id')->nullable();
            $table->bigInteger('business_product_id')->nullable();
            $table->string('product_name')->nullable();
            $table->decimal('price')->nullable();
            $table->string('currency')->nullable();
            $table->string('unit_code')->nullable();
            $table->decimal('on_hand')->nullable();
            $table->decimal('reserved')->nullable();
            $table->decimal('physical_available')->nullable();
            $table->decimal('sellable_available')->nullable();
        });

        Schema::create('v_inventory_batch_balances', function (Blueprint $table) {
            $table->bigInteger('batch_id')->nullable();
            $table->bigInteger('business_product_id')->nullable();
            $table->string('lot_code')->nullable();
            $table->date('expiration_date')->nullable();
            $table->decimal('on_hand')->nullable();
        });

        Schema::create('v_ledger_balances', function (Blueprint $table) {
            $table->bigInteger('ledger_account_id')->nullable();
            $table->string('code')->nullable();
            $table->string('name')->nullable();
            $table->string('currency')->nullable();
            $table->decimal('net_debit')->nullable();
        });

        Schema::create('v_preorder_totals', function (Blueprint $table) {
            $table->bigInteger('preorder_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->string('status')->nullable();
            $table->bigInteger('sale_id')->nullable();
            $table->decimal('quoted_total')->nullable();
        });

        Schema::create('v_sale_payment_totals', function (Blueprint $table) {
            $table->bigInteger('sale_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->string('currency')->nullable();
            $table->decimal('total')->nullable();
            $table->decimal('captured')->nullable();
            $table->decimal('refunded')->nullable();
            $table->decimal('net_paid')->nullable();
            $table->decimal('outstanding')->nullable();
        });

        Schema::create('v_sales_daily', function (Blueprint $table) {
            $table->bigInteger('business_id')->nullable();
            $table->date('business_date')->nullable();
            $table->string('currency')->nullable();
            $table->string('channel')->nullable();
            $table->bigInteger('sale_count')->nullable();
            $table->decimal('merchandise')->nullable();
            $table->decimal('discounts')->nullable();
            $table->decimal('taxes')->nullable();
            $table->decimal('delivery_fees')->nullable();
            $table->decimal('gross_total')->nullable();
        });

        Schema::create('v_settlement_payouts', function (Blueprint $table) {
            $table->bigInteger('settlement_id')->nullable();
            $table->string('type')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('courier_id')->nullable();
            $table->string('currency')->nullable();
            $table->string('status')->nullable();
            $table->decimal('net_payable')->nullable();
            $table->decimal('paid')->nullable();
            $table->decimal('outstanding')->nullable();
        });

        Schema::create('v_store_credit_balances', function (Blueprint $table) {
            $table->bigInteger('store_credit_id')->nullable();
            $table->bigInteger('business_id')->nullable();
            $table->bigInteger('user_id')->nullable();
            $table->decimal('credit_limit')->nullable();
            $table->decimal('balance')->nullable();
            $table->decimal('available')->nullable();
        });

        Schema::create('winback_sends', function (Blueprint $table) {
            $table->bigInteger('id');
            $table->bigInteger('user_id');
            $table->bigInteger('coupon_id')->nullable();
            $table->string('coupon_code');
            $table->integer('inactive_days');
            $table->bigInteger('sent_by')->nullable();
            $table->timestamp('sent_at');
        });
    }
};
