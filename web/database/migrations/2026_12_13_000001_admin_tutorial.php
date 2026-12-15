<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** The guided tour (decision 55): where each staff member is in it, per studio. Additive only. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('studio_users', function (Blueprint $table) {
            $table->string('tutorial_step', 20)->nullable(); // the step they're on
            $table->json('tutorial_steps')->nullable(); // {"studio": "done", "import": "skipped", …}: steps they moved past
            $table->timestamp('tutorial_started_at')->nullable();
            $table->timestamp('tutorial_dismissed_at')->nullable(); // "Not now" or "Hide the tour"
            $table->timestamp('tutorial_finished_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('studio_users', function (Blueprint $table) {
            $table->dropColumn(['tutorial_step', 'tutorial_steps', 'tutorial_started_at', 'tutorial_dismissed_at', 'tutorial_finished_at']);
        });
    }
};
