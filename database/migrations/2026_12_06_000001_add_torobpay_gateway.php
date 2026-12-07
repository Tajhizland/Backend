<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Gateway IDs are persisted in existing orders. Never overwrite another gateway.
        if (DB::table('gateways')->where('id', 5)->exists()) {
            throw new RuntimeException('Gateway ID 5 is already in use; resolve the gateway ID before enabling TorobPay.');
        }
        Schema::table('products', function (Blueprint $table) {
            $table->unsignedTinyInteger('allow_torobpay')->default(0);
            $table->unsignedInteger('torobpay_extra_price')->default(0);
        });
        Schema::table('order_items', fn (Blueprint $table) => $table->unsignedBigInteger('torobpay_fee')->default(0));
        Schema::table('orders', function (Blueprint $table) {
            $table->string('torobpay_transaction_id', 64)->nullable()->unique();
            $table->text('torobpay_payment_token')->nullable();
            $table->text('torobpay_payment_url')->nullable();
            $table->unsignedBigInteger('torobpay_amount')->nullable();
        });
        DB::table('gateways')->insert([
            'id' => 5, 'name' => 'ترب‌پی', 'status' => 0, 'extra_price' => 0,
            'description' => 'پرداخت اعتباری با ترب‌پی', 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('gateways')->where('id', 5)->delete();
        Schema::table('orders', function (Blueprint $table) {
            $table->dropUnique(['torobpay_transaction_id']);
            $table->dropColumn(['torobpay_transaction_id', 'torobpay_payment_token', 'torobpay_payment_url', 'torobpay_amount']);
        });
        Schema::table('order_items', fn (Blueprint $table) => $table->dropColumn('torobpay_fee'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['allow_torobpay', 'torobpay_extra_price']));
    }
};
