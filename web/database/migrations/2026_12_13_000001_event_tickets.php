<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Event tickets (decision 56): a show, showcase, recital or workshop that anyone can buy tickets
 * for, with or without an account.
 *
 * - studio_events: the event, with its date, venue and how many people fit.
 * - ticket_types: what's on sale for it ("Adult" $20, "Kid 10 & under" $0), each with an optional limit.
 * - ticket_purchases: one buyer's tickets. "pending" holds them while the buyer pays; "active" once
 *   paid (or free, or sold at the door); "cancelled" or "released" (the payment never came) after.
 *   The token is the buyer's private link to their tickets.
 * - tickets: one per person at the door, with a code to check them in.
 * - order_items.ticket_purchase_id: the sale, online or at the door.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('studio_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('studio_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->dateTime('starts_at'); // UTC
            $table->dateTime('ends_at')->nullable();
            $table->string('venue', 120)->nullable();   // "Sunset Cirque Studio"
            $table->string('address', 190)->nullable(); // "2051 Sinclair St, Gillette, WY"
            $table->text('description')->nullable();
            $table->unsignedInteger('capacity')->nullable(); // most tickets in all; null = no limit
            $table->unsignedSmallInteger('max_per_order')->default(10);
            $table->boolean('published')->default(false); // shown on the studio's site
            $table->boolean('sales_open')->default(true);
            $table->timestamps();
            $table->index(['studio_id', 'starts_at']);
        });

        Schema::create('ticket_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('studio_id')->constrained()->cascadeOnDelete();
            $table->foreignId('studio_event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('description', 160)->nullable(); // "Bring two cans of food"
            $table->unsignedInteger('price_cents');
            $table->unsignedInteger('capacity')->nullable(); // most of this type; null = only the event's limit
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->index(['studio_event_id', 'position']);
        });

        Schema::create('ticket_purchases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('studio_id')->constrained()->cascadeOnDelete();
            $table->foreignId('studio_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // when bought signed in
            $table->string('buyer_name', 120);
            $table->string('buyer_email', 190)->nullable(); // staff can sell at the door without one
            $table->string('status', 10); // pending | active | cancelled | released
            $table->string('source', 10); // web | staff
            $table->unsignedSmallInteger('quantity');
            $table->unsignedInteger('total_cents')->default(0);
            $table->string('token', 40)->unique(); // the buyer's private link
            $table->timestamp('purchased_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['studio_event_id', 'status']);
        });

        Schema::create('tickets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('studio_id')->constrained()->cascadeOnDelete();
            $table->foreignId('studio_event_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_purchase_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ticket_type_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type_name', 80); // the name at the time of sale
            $table->unsignedInteger('price_cents');
            $table->string('code', 12)->unique(); // "K7Q2M9XD", for the door
            $table->timestamp('checked_in_at')->nullable();
            $table->foreignId('checked_in_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['studio_event_id', 'ticket_type_id']);
        });

        Schema::table('order_items', function (Blueprint $table) {
            $table->foreignId('ticket_purchase_id')->nullable()->after('series_enrollment_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('order_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('ticket_purchase_id'));
        Schema::dropIfExists('tickets');
        Schema::dropIfExists('ticket_purchases');
        Schema::dropIfExists('ticket_types');
        Schema::dropIfExists('studio_events');
    }
};
