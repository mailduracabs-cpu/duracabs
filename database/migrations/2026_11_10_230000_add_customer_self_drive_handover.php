<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('self_drive_bookings', function (Blueprint $table): void {
            $table->boolean('customer_pickup_required')->default(false);
        });

        Schema::create('self_drive_booking_calls', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('self_drive_booking_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('caller_id');
            $table->unsignedBigInteger('recipient_id');
            $table->uuid('room')->unique();
            $table->timestamp('created_at');
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('ended_at')->nullable();
            $table->index(['recipient_id', 'created_at']);
        });

        Schema::create('self_drive_booking_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('self_drive_booking_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('sender_id');
            $table->unsignedBigInteger('recipient_id');
            $table->string('body', 1000);
            $table->timestamp('created_at');
            $table->index(['self_drive_booking_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('self_drive_booking_messages');
        Schema::dropIfExists('self_drive_booking_calls');
        Schema::table('self_drive_bookings', fn (Blueprint $table) => $table->dropColumn('customer_pickup_required'));
    }
};
