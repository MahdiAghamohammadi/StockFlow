<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->foreignId('warehouse_id')->index()->constrained()->restrictOnDelete();
            $table->string('type', 20);
            $table->bigInteger('quantity');
            $table->uuid('reference_id')->nullable()->index();
            $table->foreignId('created_by')->index()->constrained('users')->restrictOnDelete();
            $table->timestampTz('created_at')->useCurrent();
            $table->index(['product_id', 'id']);
        });
        DB::statement('ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_quantity_positive CHECK (quantity > 0)');
        DB::statement("ALTER TABLE stock_movements ADD CONSTRAINT stock_movements_type_valid CHECK (type IN ('in', 'out', 'transfer_in', 'transfer_out'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('stock_movements');
    }
};
