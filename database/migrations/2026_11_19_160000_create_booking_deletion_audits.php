<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('booking_deletion_audits', function (Blueprint $table): void {
            $table->id();
            $table->uuid('verification_id')->unique();
            $table->unsignedBigInteger('staff_id')->index();
            $table->string('staff_name');
            $table->string('reason', 250);
            $table->json('records');
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('booking_deletion_audits');
    }
};
