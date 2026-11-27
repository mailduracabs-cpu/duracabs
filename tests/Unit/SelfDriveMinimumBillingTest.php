<?php

namespace Tests\Unit;

use App\Models\Vehicle;
use App\Services\SelfDrivePricingService;
use Carbon\Carbon;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

class SelfDriveMinimumBillingTest extends TestCase
{
    public function test_short_slot_uses_daily_rent_without_extending_the_booking(): void
    {
        $vehicle = (new Vehicle())->forceFill([
            'minimum_booking_hours' => 24,
            'hourly_price' => 120,
            'daily_price' => 2500,
            'security_deposit' => 5000,
        ]);
        $start = Carbon::parse('2030-01-01 10:00:00');

        foreach ([1, 23, 24] as $duration) {
            $end = $start->copy()->addHours($duration);
            $pricing = (new SelfDrivePricingService())->calculate($vehicle, $start, $end);

            $this->assertSame($duration, $pricing['selected_hours']);
            $this->assertSame(24, $pricing['chargeable_hours']);
            $this->assertSame($end->toDateTimeString(), $pricing['end_datetime']);
            $this->assertSame(2500.0, $pricing['rent']);
            $this->assertSame(7500.0, $pricing['payable_amount']);
        }
    }

    public function test_billing_floor_comes_from_the_vehicle_configuration(): void
    {
        $vehicle = (new Vehicle())->forceFill([
            'minimum_booking_hours' => 3,
            'hourly_price' => 150,
        ]);

        $pricing = (new SelfDrivePricingService())->calculate(
            $vehicle, '2030-01-01 10:00:00', '2030-01-01 11:00:00',
        );

        $this->assertSame(1, $pricing['selected_hours']);
        $this->assertSame(3, $pricing['chargeable_hours']);
        $this->assertSame(450.0, $pricing['rent']);
    }

    public function test_maximum_bookable_duration_is_still_enforced(): void
    {
        $vehicle = (new Vehicle())->forceFill([
            'minimum_booking_hours' => 24,
            'maximum_booking_hours' => 48,
            'daily_price' => 2500,
        ]);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Maximum booking duration is 48 hour(s).');

        (new SelfDrivePricingService())->calculate(
            $vehicle, '2030-01-01 10:00:00', '2030-01-03 11:00:00',
        );
    }
}
