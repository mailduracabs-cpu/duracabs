<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('staff_booking_payment_links', function (Blueprint $table): void {
            $table->string('staff_name')->nullable();
            $table->timestamp('payment_confirmed_at')->nullable();
            $table->unsignedBigInteger('confirmed_by_staff_id')->nullable();
            $table->string('confirmed_by_staff_name')->nullable();
        });

        Schema::table('staff_booking_refunds', function (Blueprint $table): void {
            $table->string('staff_name')->nullable();
        });

        Schema::create('staff_account_creations', function (Blueprint $table): void {
            $table->unsignedBigInteger('user_id')->primary();
            $table->unsignedBigInteger('staff_id')->index();
            $table->string('staff_name');
            $table->string('account_type', 20);
            $table->timestamp('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_account_creations');
        Schema::table('staff_booking_refunds', fn (Blueprint $table) => $table->dropColumn('staff_name'));
        Schema::table('staff_booking_payment_links', fn (Blueprint $table) => $table->dropColumn([
            'staff_name', 'payment_confirmed_at', 'confirmed_by_staff_id', 'confirmed_by_staff_name',
        ]));
    }
};
