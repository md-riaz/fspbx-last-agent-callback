<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('last_agent_callbacks', function (Blueprint $table): void {
            $table->uuid('uuid')->primary();
            $table->uuid('domain_uuid');
            $table->uuid('route_uuid');
            $table->string('customer_number', 32);
            $table->string('presented_did', 32);
            $table->uuid('agent_uuid');
            $table->uuid('extension_uuid');
            $table->uuid('source_call_uuid')->nullable();
            $table->uuid('original_queue_uuid')->nullable();
            $table->string('fallback_destination', 255)->nullable();
            $table->string('status', 24)->default('active');
            $table->unsignedInteger('version')->default(1);
            $table->timestampTz('expires_at');
            $table->timestampTz('claimed_at')->nullable();
            $table->uuid('claimed_call_uuid')->nullable();
            $table->timestampTz('answered_at')->nullable();
            $table->timestampTz('consumed_at')->nullable();
            $table->string('last_failure_reason', 64)->nullable();
            $table->timestampsTz();

        });

        DB::statement("create unique index last_agent_callbacks_active_unique on last_agent_callbacks (domain_uuid, route_uuid, customer_number) where status in ('active', 'claimed')");
        DB::statement("create index last_agent_callbacks_lookup_active_idx on last_agent_callbacks (domain_uuid, presented_did, customer_number, expires_at) where status in ('active', 'claimed')");
    }

    public function down(): void
    {
        Schema::dropIfExists('last_agent_callbacks');
    }
};