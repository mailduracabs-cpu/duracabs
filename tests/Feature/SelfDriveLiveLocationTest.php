<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SelfDriveLiveLocationTest extends TestCase
{
    private const PATH = '/api/v1/self-drive/booking/SD-TEST/live-location';
    private const STATUS_PATH = '/api/v1/self-drive/booking-status';
    private const COORDINATES = ['latitude' => 27.17, 'longitude' => 78.04, 'sharing_enabled' => true];

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'database.default' => 'self_drive_location_test',
            'database.connections.self_drive_location_test' => [
                'driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '',
            ],
        ]);
        Schema::create('self_drive_bookings', function (Blueprint $table): void {
            $table->id();
            $table->string('booking_no');
            $table->unsignedBigInteger('customer_id');
            $table->string('status');
            $table->string('booking_status');
            $table->string('vendor_confirmation_status')->default('pending');
            $table->string('payment_status');
            $table->timestamp('trip_start_datetime')->nullable();
            $table->timestamp('trip_end_datetime')->nullable();
            $table->timestamp('return_otp_verified_at')->nullable();
            $table->decimal('customer_live_lat', 10, 7)->nullable();
            $table->decimal('customer_live_lng', 11, 7)->nullable();
            $table->boolean('location_sharing_enabled')->default(false);
            $table->timestamp('customer_live_location_updated_at')->nullable();
            $table->timestamps();
        });
        DB::table('self_drive_bookings')->insert([
            'booking_no' => 'SD-TEST', 'customer_id' => 10, 'status' => 'pending',
            'booking_status' => 'pending_vendor_confirmation', 'payment_status' => 'partial',
        ]);
    }

    private function login(int $id): void
    {
        Sanctum::actingAs((new User())->setRawAttributes(['id' => $id], true));
    }

    public function test_booking_owner_can_share_before_pickup_and_clear_the_fix(): void
    {
        $this->login(10);
        $status = ['booking_id' => 'SD-TEST', 'location_status_only' => true];
        $this->postJson(self::STATUS_PATH, $status)->assertOk()
            ->assertJsonPath('data.live_location_state', 'waiting_for_vendor');
        $this->postJson(self::PATH, self::COORDINATES)->assertUnprocessable();
        $this->assertNull(DB::table('self_drive_bookings')->value('customer_live_lat'));

        DB::table('self_drive_bookings')->update([
            'vendor_confirmation_status' => 'confirmed', 'booking_status' => 'documents_required',
        ]);
        $this->postJson(self::STATUS_PATH, $status)->assertOk()
            ->assertJsonPath('data.live_location_state', 'ready');
        $this->postJson(self::PATH, ['latitude' => 27.17, 'longitude' => 78.04])
            ->assertUnprocessable();
        $this->postJson(self::PATH, self::COORDINATES)->assertOk()
            ->assertJsonPath('data.location_sharing_enabled', true);
        $this->assertEquals(27.17, DB::table('self_drive_bookings')->value('customer_live_lat'));
        $this->assertSame('documents_required', DB::table('self_drive_bookings')->value('booking_status'));
        $this->assertNull(DB::table('self_drive_bookings')->value('trip_start_datetime'));

        $this->postJson(self::PATH.'/stop')->assertOk()
            ->assertJsonPath('data.location_sharing_enabled', false);
        $this->assertNull(DB::table('self_drive_bookings')->value('customer_live_lat'));
        $this->assertNull(DB::table('self_drive_bookings')->value('customer_live_lng'));
    }

    public function test_guest_and_other_customer_cannot_share(): void
    {
        $this->postJson(self::PATH, self::COORDINATES)->assertUnauthorized();
        $this->postJson('/api/v1/self-drive/vendor-confirm', ['booking_id' => 1])->assertUnauthorized();
        $this->login(11);
        $this->postJson(self::STATUS_PATH, ['booking_id' => 'SD-TEST', 'location_status_only' => true])->assertNotFound();
        $this->postJson(self::PATH, self::COORDINATES + ['customer_id' => 10])->assertForbidden();
        $this->postJson(self::PATH.'/stop')->assertForbidden();
        $this->assertNull(DB::table('self_drive_bookings')->value('customer_live_lat'));
    }

    public function test_payment_draft_and_return_reject_updates(): void
    {
        $this->login(10);
        foreach (['pending_payment', 'cancelled', 'completed', 'end_otp_generated'] as $stage) {
            DB::table('self_drive_bookings')->update([
                'booking_status' => $stage,
                'status' => $stage === 'end_otp_generated' ? 'running' : 'pending',
                'vendor_confirmation_status' => 'confirmed',
            ]);
            $this->postJson(self::PATH, self::COORDINATES)->assertUnprocessable();
        }
        $this->assertNull(DB::table('self_drive_bookings')->value('customer_live_lat'));
    }
}
