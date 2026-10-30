<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('idempotency_records', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('operation', 64);
            $table->char('key', 64);
            $table->char('request_hash', 64);
            // Null only for the uncommitted claim, completed before commit.
            $table->smallInteger('status_code')->nullable();
            $table->jsonb('response_payload')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'operation', 'key']);
        });
        DB::statement("ALTER TABLE idempotency_records ADD CONSTRAINT idempotency_operation_valid CHECK (operation IN ('api.v1.inventory.stock-in', 'api.v1.inventory.stock-out', 'api.v1.inventory.transfers', 'api.v1.orders.store'))");
        DB::statement("ALTER TABLE idempotency_records ADD CONSTRAINT idempotency_hashes_valid CHECK (key ~ '^[a-f0-9]{64}$' AND request_hash ~ '^[a-f0-9]{64}$')");
        DB::statement("ALTER TABLE idempotency_records ADD CONSTRAINT idempotency_response_valid CHECK ((status_code IS NULL AND response_payload IS NULL) OR (status_code IS NOT NULL AND status_code BETWEEN 200 AND 299 AND response_payload IS NOT NULL AND jsonb_typeof(response_payload) = 'object'))");
    }

    public function down(): void
    {
        Schema::dropIfExists('idempotency_records');
    }
};
