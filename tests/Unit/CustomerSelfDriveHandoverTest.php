<?php

namespace Tests\Unit;

use App\Models\SelfDriveBooking;
use App\Models\User;
use App\Services\CustomerSelfDriveHandover as Handover;
use Tests\TestCase;

class CustomerSelfDriveHandoverTest extends TestCase
{
    public function test_pickup_requires_acceptance_approved_kyc_and_pickup_time(): void
    {
        $this->travelTo(now()->startOfDay()->addHours(10));
        $booking = new SelfDriveBooking();
        $booking->forceFill([
            'customer_pickup_required' => true,
            'vendor_confirmation_status' => 'pending',
            'status' => 'confirmed', 'booking_status' => 'confirmed',
            'start_datetime' => now()->addHour(), 'end_datetime' => now()->addDay(),
            'transporter_profile_id' => 42,
        ]);
        $customer = new User();
        $this->assertFalse(Handover::canPickup($booking, $customer));
        $booking->vendor_confirmation_status = 'confirmed';
        $this->assertFalse(Handover::canChat($booking, $customer));
        $customer->forceFill(['kyc_status' => User::KYC_VENDOR_APPROVED]);
        $this->assertTrue(Handover::canChat($booking, $customer));
        $this->assertFalse(Handover::canPickup($booking, $customer));
        $this->travel(1)->hours();
        $this->assertTrue(Handover::canPickup($booking, $customer));
        $booking->forceFill(['status' => 'cancelled']);
        $this->assertFalse(Handover::canChat($booking, $customer));
        $this->assertFalse(Handover::canPickup($booking, $customer));
    }

    public function test_vehicle_documents_only_unlock_after_actual_handover(): void
    {
        $booking = new SelfDriveBooking();
        $booking->forceFill(['customer_pickup_required' => true, 'pickup_otp_verified_at' => now()]);
        $this->assertFalse(Handover::documentsUnlocked($booking));
        $booking->forceFill(['trip_start_datetime' => now()]);
        $this->assertFalse(Handover::documentsUnlocked($booking));
        $booking->forceFill(['pickup_images' => ['pickup-photo.jpg']]);
        $this->assertTrue(Handover::documentsUnlocked($booking));
        $booking->forceFill(['customer_pickup_required' => false, 'pickup_images' => []]);
        $this->assertTrue(Handover::documentsUnlocked($booking));
    }

    public function test_contact_filters_keep_regular_chat_available(): void
    {
        $this->assertTrue(Handover::containsContactDetails('Call +91 98765-43210'));
        $this->assertTrue(Handover::containsContactDetails('९८७६५ ४३२१०'));
        $this->assertTrue(Handover::containsContactDetails('wa.me/example'));
        $this->assertTrue(Handover::containsContactDetails('me@example.com'));
        $this->assertFalse(Handover::containsContactDetails('See you at Gate 2 around 10:30.'));
    }
}
