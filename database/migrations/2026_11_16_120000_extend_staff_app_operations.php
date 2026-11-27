<?php

use App\Services\StaffAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Spatie\Permission\Models\Permission;

return new class extends Migration
{
    private const PERMISSIONS = [
        StaffAccess::INQUIRIES, StaffAccess::FOLLOW_UP, StaffAccess::WITH_DRIVER,
        StaffAccess::SELF_DRIVE, StaffAccess::COLLECT,
    ];

    public function up(): void
    {
        Schema::table('staff_booking_creations', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->unsignedBigInteger('self_drive_booking_id')->nullable()->unique();
            $table->unsignedBigInteger('lead_id')->nullable();
        });

        Schema::table('staff_booking_payment_links', function (Blueprint $table): void {
            $table->unsignedBigInteger('order_id')->nullable()->change();
            $table->unsignedBigInteger('self_drive_booking_id')->nullable()->index();
        });

        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }
    }

    public function down(): void
    {
        if (DB::table('staff_booking_creations')->whereNotNull('self_drive_booking_id')->exists()
            || DB::table('staff_booking_payment_links')->whereNotNull('self_drive_booking_id')->exists()) {
            throw new RuntimeException('Self Drive staff records exist. Preserve their booking and payment history before reverting this migration.');
        }
        Schema::table('staff_booking_payment_links', function (Blueprint $table): void {
            $table->dropIndex(['self_drive_booking_id']);
            $table->dropColumn('self_drive_booking_id');
            $table->unsignedBigInteger('order_id')->nullable(false)->change();
        });
        Schema::table('staff_booking_creations', function (Blueprint $table): void {
            $table->dropUnique(['self_drive_booking_id']);
            $table->dropColumn(['self_drive_booking_id', 'lead_id']);
            $table->unsignedBigInteger('order_id')->nullable(false)->change();
        });

        Permission::query()->where('guard_name', 'web')->whereIn('name', self::PERMISSIONS)->get()->each->delete();
    }
};
