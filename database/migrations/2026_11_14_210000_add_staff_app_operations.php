<?php

use App\Services\StaffAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasColumn('orders', 'extraOptions')) {
            Schema::table('orders', fn (Blueprint $table) => $table->json('extraOptions')->nullable());
        }

        // Older installations created these foreign keys as required, despite the
        // order only receiving its assignment later in the booking workflow.
        $assignments = ['driver_id', 'transporter_id', 'vehicle_id'];
        foreach (Schema::getColumns('orders') as $column) {
            if (in_array($column['name'], $assignments, true) && ! $column['nullable']) {
                Schema::table('orders', fn (Blueprint $table) => $table->unsignedBigInteger($column['name'])->nullable()->change());
            }
        }

        Schema::create('staff_booking_creations', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->unique();
            $table->unsignedBigInteger('staff_id')->index();
            $table->string('staff_name');
            $table->uuid('request_id')->unique();
            $table->timestamp('created_at')->index();
        });

        Schema::create('staff_lead_follow_ups', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('lead_id')->index();
            $table->unsignedBigInteger('staff_id');
            $table->string('staff_name');
            $table->string('status', 30);
            $table->text('note')->nullable();
            $table->timestamp('follow_up_at')->nullable();
            $table->timestamp('created_at');
        });

        Schema::create('staff_booking_payment_links', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('order_id')->index();
            $table->unsignedBigInteger('staff_id');
            $table->string('reference', 40)->unique();
            $table->unsignedBigInteger('amount');
            $table->string('link_id')->nullable()->unique();
            $table->string('url')->nullable();
            $table->string('gateway_order_id')->nullable();
            $table->string('payment_id')->nullable()->unique();
            $table->string('status', 30)->default('creating');
            $table->timestamps();
        });

        Schema::create('staff_booking_refunds', function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('link_id')->index();
            $table->unsignedBigInteger('staff_id');
            $table->uuid('request_id')->unique();
            $table->unsignedBigInteger('amount');
            $table->string('reason', 255);
            $table->string('refund_id')->nullable()->unique();
            $table->string('status', 30)->default('submitting');
            $table->timestamps();
        });

        Permission::findOrCreate(StaffAccess::ACCESS, 'web');
        Permission::findOrCreate(StaffAccess::REFUND, 'web');
    }

    public function down(): void
    {
        Schema::dropIfExists('staff_booking_refunds');
        Schema::dropIfExists('staff_booking_payment_links');
        Schema::dropIfExists('staff_lead_follow_ups');
        Schema::dropIfExists('staff_booking_creations');
    }
};
