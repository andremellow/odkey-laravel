<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The phone's checking key, which may only deny, and when the phone made it (Unix seconds, as signed).
        Schema::table('odkey_devices', function (Blueprint $table) {
            $table->text('call_public_key')->nullable();
            $table->unsignedBigInteger('call_key_issued_at')->nullable();
        });

        // The request each phone got, when an approval was asked of more than one.
        Schema::create('odkey_approval_requests', function (Blueprint $table) {
            $table->string('id', 26)->primary();
            $table->string('approval_id', 26)->index();
            $table->foreignId('device_id')->index()->constrained('odkey_devices')->cascadeOnDelete();
            $table->string('sealed_hash', 64);
            $table->timestamp('expires_at');
            // The phone's answer, only once its signature was checked.
            $table->string('decision', 16)->nullable(); // approved | denied
            $table->unsignedInteger('ttl_granted')->nullable();
            // When it was answered, or could no longer be.
            $table->timestamp('ended_at')->nullable();
            $table->timestamps();
            $table->foreign('approval_id')->references('id')->on('odkey_approvals')->cascadeOnDelete();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('odkey_approval_requests');
        Schema::table('odkey_devices', function (Blueprint $table) {
            $table->dropColumn(['call_public_key', 'call_key_issued_at']);
        });
    }
};
