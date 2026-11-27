<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('self_drive_bookings', function (Blueprint $table): void {
            $table->string('staff_fare_override_reason', 250)->nullable();
        });
        Schema::create('staff_booking_whatsapp', function (Blueprint $table): void {
            $table->id();
            $table->string('booking_source', 20);
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('link_id')->default(0);
            $table->unsignedBigInteger('staff_id');
            $table->string('staff_name');
            $table->string('status', 20);
            $table->string('message_id')->nullable();
            $table->string('error', 100)->nullable();
            $table->timestamps();
            $table->unique(['booking_source', 'booking_id', 'link_id'], 'staff_booking_whatsapp_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_booking_whatsapp');
        Schema::table('self_drive_bookings', fn (Blueprint $table) => $table->dropColumn('staff_fare_override_reason'));
    }
};
