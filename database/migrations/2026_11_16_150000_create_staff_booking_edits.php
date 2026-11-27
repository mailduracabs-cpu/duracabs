<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_booking_edits', function (Blueprint $table): void {
            $table->id();
            $table->string('booking_source', 20);
            $table->unsignedBigInteger('booking_id');
            $table->unsignedBigInteger('staff_id');
            $table->string('staff_name');
            $table->text('remarks');
            $table->timestamp('created_at');
            $table->index(['booking_source', 'booking_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_booking_edits');
    }
};
