<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orders', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('created_by')->index()->constrained('users')->restrictOnDelete();
            $table->foreignId('warehouse_id')->index()->constrained()->restrictOnDelete();
            $table->string('status', 20)->default('pending')->index();
            $table->decimal('total_amount', 18, 2);
            $table->timestamps();
        });
        DB::statement("ALTER TABLE orders ADD CONSTRAINT orders_status_valid CHECK (status IN ('pending', 'confirmed', 'fulfilled', 'cancelled'))");
        DB::statement('ALTER TABLE orders ADD CONSTRAINT orders_total_nonnegative CHECK (total_amount >= 0)');
        Schema::create('order_items', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('order_id')->constrained()->restrictOnDelete();
            $table->foreignId('product_id')->index()->constrained()->restrictOnDelete();
            $table->string('product_name');
            $table->string('sku', 64);
            $table->bigInteger('quantity');
            $table->decimal('unit_price', 15, 2);
            $table->decimal('line_total', 18, 2);
            $table->timestamps();
            $table->unique(['order_id', 'product_id']);
        });
        DB::statement('ALTER TABLE order_items ADD CONSTRAINT order_items_quantity_positive CHECK (quantity > 0), ADD CONSTRAINT order_items_prices_nonnegative CHECK (unit_price >= 0 AND line_total >= 0)');
        Schema::table('stock_balances', function (Blueprint $table): void {
            $table->bigInteger('reserved_quantity')->default(0);
        });
        DB::statement('ALTER TABLE stock_balances ADD CONSTRAINT stock_balances_reserved_nonnegative CHECK (reserved_quantity >= 0), ADD CONSTRAINT stock_balances_reserved_within_quantity CHECK (quantity >= reserved_quantity)');
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->foreignId('order_id')->nullable()->index()->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('order_id');
        });
        DB::statement('ALTER TABLE stock_balances DROP CONSTRAINT stock_balances_reserved_nonnegative, DROP CONSTRAINT stock_balances_reserved_within_quantity');
        Schema::table('stock_balances', function (Blueprint $table): void {
            $table->dropColumn('reserved_quantity');
        });
        Schema::dropIfExists('order_items');
        Schema::dropIfExists('orders');
    }
};
