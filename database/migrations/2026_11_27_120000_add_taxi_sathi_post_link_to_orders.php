<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a with-driver booking (orders) to the Taxi Sathi marketplace post created
 * from the admin "Post" button, so the same booking is not posted twice.
 */
return new class extends Migration {
    public function up(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->unsignedBigInteger('partner_market_post_id')->nullable()->index();
            $table->timestamp('partner_market_posted_at')->nullable();
            $table->unsignedBigInteger('partner_market_posted_by')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropIndex(['partner_market_post_id']);
            $table->dropColumn(['partner_market_post_id', 'partner_market_posted_at', 'partner_market_posted_by']);
        });
    }
};
