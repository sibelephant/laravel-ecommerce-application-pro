<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table) {
            $table->uuid('checkout_key')->nullable()->unique();
            $table->string('checkout_signature', 64)->nullable();
            $table->string('checkout_payload_hash', 64)->nullable();
            $table->string('inventory_status')->default('not_reserved');
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->json('attribute_ids')->nullable();
        });

        Schema::create('paypal_webhook_events', function (Blueprint $table) {
            $table->id();
            $table->string('event_id')->unique();
            $table->string('event_type');
            $table->string('paypal_order_id')->nullable()->index();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('paypal_webhook_events');

        Schema::table('order_items', function (Blueprint $table) {
            $table->dropColumn('attribute_ids');
        });

        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['checkout_key']);
            $table->dropColumn([
                'checkout_key',
                'checkout_signature',
                'checkout_payload_hash',
                'inventory_status',
            ]);
        });
    }
};
