<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Book every week (decision 54): one person, one weekly class, booked a few weeks ahead while a membership covers it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('weekly_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('studio_id')->constrained()->cascadeOnDelete();
            $table->foreignId('program_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // the account that pays
            $table->foreignId('apparatus_id')->nullable()->constrained('apparatus')->nullOnDelete(); // the same apparatus each week, where it's free
            $table->boolean('online')->default(false); // a hybrid class's online spot
            $table->timestamp('stopped_at')->nullable();
            $table->string('stopped_reason', 20)->nullable(); // member, staff, removed
            $table->timestamps();
            $table->index(['studio_id', 'stopped_at']);
            $table->index(['attendee_id', 'program_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('weekly_bookings');
    }
};
