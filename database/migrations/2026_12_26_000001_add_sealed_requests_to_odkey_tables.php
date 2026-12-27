<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The iPhone's key that requests are sealed with. Null until its odkey app is new enough.
        Schema::table('odkey_devices', function (Blueprint $table) {
            $table->text('box_public_key')->nullable();
        });

        // SHA-256 of what was sealed, which the iPhone's answer names. Null: asked in the clear.
        Schema::table('odkey_approvals', function (Blueprint $table) {
            $table->string('sealed_hash', 64)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('odkey_devices', function (Blueprint $table) {
            $table->dropColumn('box_public_key');
        });
        Schema::table('odkey_approvals', function (Blueprint $table) {
            $table->dropColumn('sealed_hash');
        });
    }
};
