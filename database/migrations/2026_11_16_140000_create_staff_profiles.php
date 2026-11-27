<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('staff_profiles', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->string('contact_mobile', 16)->nullable();
            $table->string('whatsapp_number', 16)->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamp('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_profiles');
    }
};
