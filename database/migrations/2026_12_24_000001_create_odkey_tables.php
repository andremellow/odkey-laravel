<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The iPhones each person linked. Only public keys: nothing here opens anything.
        Schema::create('odkey_devices', function (Blueprint $table) {
            $table->id();
            $table->morphs('owner');
            $table->string('link_id', 26)->unique();
            $table->string('iphone_id', 64);
            $table->string('name', 120)->nullable();
            $table->text('public_key');
            $table->string('short_code', 7);
            $table->timestamp('linked_at');
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        // One row per approval asked. The request id is the one the iPhone signed its answer for.
        Schema::create('odkey_approvals', function (Blueprint $table) {
            $table->string('id', 26)->primary();
            $table->morphs('owner');
            $table->foreignId('device_id')->constrained('odkey_devices')->cascadeOnDelete();
            $table->string('action', 120);
            $table->string('payload_hash', 64);
            $table->string('summary', 500);
            $table->string('policy', 16);
            $table->unsignedInteger('ttl_requested');
            $table->string('status', 16)->default('pending'); // pending | approved | denied | expired | consumed
            $table->timestamp('expires_at');
            $table->timestamp('approved_until')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('consumed_at')->nullable();
            $table->timestamps();
            $table->index(['owner_type', 'owner_id', 'action', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odkey_approvals');
        Schema::dropIfExists('odkey_devices');
    }
};
