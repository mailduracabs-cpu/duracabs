<?php

namespace App\Services;

use App\Models\SelfDriveBooking;
use App\Models\User;

final class CustomerSelfDriveHandover
{
    public const PHOTOS = ['front', 'back', 'left', 'right', 'odometer'];

    public static function required(SelfDriveBooking $booking): bool
    {
        return (bool) $booking->customer_pickup_required;
    }

    public static function documentsUnlocked(SelfDriveBooking $booking): bool
    {
        // The scheduled date and the old OTP are not evidence of an actual handover.
        return filled($booking->trip_start_datetime)
            && (! self::required($booking) || ! empty($booking->pickup_images));
    }

    public static function kycApproved(SelfDriveBooking $booking, ?User $customer): bool
    {
        return $booking->vendor_confirmation_status === 'confirmed'
            && ($customer?->isKycApproved() ?? false);
    }

    public static function canUploadPickupPhotos(SelfDriveBooking $booking, ?User $customer): bool
    {
        return self::required($booking) && self::kycApproved($booking, $customer)
            && $booking->canPickup()
            && $booking->trip_start_datetime === null
            && $booking->trip_end_datetime === null
            && $booking->start_datetime !== null
            && $booking->end_datetime?->gt(now());
    }

    public static function canPickup(SelfDriveBooking $booking, ?User $customer): bool
    {
        return self::canUploadPickupPhotos($booking, $customer)
            && $booking->start_datetime->lte(now());
    }

    public static function hasPickupPhotos(SelfDriveBooking $booking): bool
    {
        return count($booking->pickup_images ?? []) === count(self::PHOTOS);
    }

    public static function canChat(SelfDriveBooking $booking, ?User $customer): bool
    {
        return self::required($booking) && self::kycApproved($booking, $customer)
            && ! $booking->isTerminal()
            && (int) $booking->transporter_profile_id > 0;
    }

    public static function containsContactDetails(string $body): bool
    {
        // Block phone-like digit groups and obvious off-app contact links.
        return preg_match('/\p{Nd}(?:[\p{Z}\s().+\-]*\p{Nd}){6,}|@|(?:https?:\/\/|www\.|wa\.me|whatsapp\.com|t\.me|tel:)/iu', $body) === 1;
    }
}
