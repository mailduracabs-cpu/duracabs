<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('customer_kyc_profiles', function (Blueprint $table): void {
            $table->foreignId('user_id')->primary()->constrained()->cascadeOnDelete();
            $table->string('state', 32);
            $table->string('method', 24);
            $table->string('environment', 8)->nullable();
            $table->text('session_ref')->nullable();
            $table->text('session_url')->nullable();
            $table->dateTime('expires_at')->nullable();
            $table->longText('evidence')->nullable();
            $table->dateTime('consented_at');
            $table->string('consent_version', 32);
            $table->dateTime('verified_at')->nullable();
            $table->timestamps();
            $table->index('state');
        });
        Schema::create('customer_kyc_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('event', 32);
            $table->string('reason', 255)->nullable();
            $table->dateTime('created_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('customer_kyc_events');
        Schema::dropIfExists('customer_kyc_profiles');
    }
};
