<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** Only for apps installed with a code from the ODKey Control Center. The others never read these. */
    public function up(): void
    {
        // The app's identity, made here by `odkey:install <code>`. Both secrets are encrypted with APP_KEY,
        // and null when the app has them in its environment.
        Schema::create('odkey_identities', function (Blueprint $table) {
            $table->id();
            $table->string('service_id', 64)->unique();
            $table->string('name', 120)->nullable();
            $table->text('private_key')->nullable();
            $table->text('subject_secret')->nullable();
            $table->boolean('current')->default(false);
            $table->timestamps();
        });

        // Who has to approve with a phone, who may not act at all, and the last order given to the Control Center.
        Schema::create('odkey_people', function (Blueprint $table) {
            $table->id();
            $table->string('owner_type');
            $table->unsignedBigInteger('owner_id');
            $table->string('subject', 128);
            // What this app enforces. Only this app changes it: new | registered | cancelled | released.
            $table->string('state', 16)->default('new');
            // The last order for the Control Center and whether it still has to arrive.
            $table->string('order_state', 16)->nullable(); // registered | removed
            $table->unsignedBigInteger('revision')->default(0);
            $table->boolean('pending')->default(false);
            $table->timestamp('ordered_at')->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('retry_at')->nullable();
            $table->string('last_error', 64)->nullable();
            // What the Control Center last said. It decides nothing about a protected action.
            $table->string('control_center_state', 16)->nullable();
            $table->string('relay_state', 16)->nullable();
            $table->timestamp('link_by')->nullable();
            // Goes up when the person's phones are cut, so a QR shown before that links nothing.
            $table->unsignedInteger('link_epoch')->default(0);
            $table->timestamps();
            $table->unique(['owner_type', 'owner_id']);
            $table->index(['pending', 'retry_at']);
        });

        // A phone cut here while the relay didn't answer: told again later.
        Schema::table('odkey_devices', function (Blueprint $table) {
            $table->boolean('unlink_pending')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('odkey_devices', function (Blueprint $table) {
            $table->dropColumn('unlink_pending');
        });
        Schema::dropIfExists('odkey_people');
        Schema::dropIfExists('odkey_identities');
    }
};
