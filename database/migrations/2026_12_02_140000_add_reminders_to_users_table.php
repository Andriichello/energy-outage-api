<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // Minutes before a scheduled outage to remind the user at, e.g. [15, 60]
            $table->json('reminders')->nullable()->after('notify_silently');
        });

        // Existing users get the default reminder too (see `User::DEFAULT_REMINDERS`)
        DB::table('users')->update(['reminders' => json_encode([30])]);

        Schema::create('sent_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->dateTime('outage_at');
            $table->unsignedSmallInteger('minutes_before');
            $table->timestamp('created_at')->nullable();

            // Claimed before sending, so a reminder is sent only once
            $table->unique(['user_id', 'outage_at', 'minutes_before']);
            $table->index('created_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('sent_reminders');

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('reminders');
        });
    }
};
