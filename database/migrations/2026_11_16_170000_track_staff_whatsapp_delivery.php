<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_booking_whatsapp', function (Blueprint $table): void {
            $table->string('event', 24)->default('request');
            $table->unsignedBigInteger('gateway_status_at')->nullable();
            $table->unique(['booking_source', 'booking_id', 'link_id', 'event'], 'staff_whatsapp_event_unique');
            $table->index('message_id', 'staff_whatsapp_message_id');
            $table->dropUnique('staff_booking_whatsapp_unique');
        });
    }

    public function down(): void
    {
        DB::table('staff_booking_whatsapp')->where('event', '!=', 'request')->delete();
        Schema::table('staff_booking_whatsapp', function (Blueprint $table): void {
            $table->unique(['booking_source', 'booking_id', 'link_id'], 'staff_booking_whatsapp_unique');
            $table->dropUnique('staff_whatsapp_event_unique');
            $table->dropIndex('staff_whatsapp_message_id');
            $table->dropColumn(['event', 'gateway_status_at']);
        });
    }
};
