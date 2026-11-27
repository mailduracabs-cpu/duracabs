<?php

namespace App\Filament\Support;

use App\Models\CustomerKycProfile;
use App\Models\Order;
use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Support\Facades\Auth;

final class CustomerAdminDetails
{
    public const LEGACY_FILES = [
        'trip_aadhaar_front' => 'aadhar_front',
        'trip_aadhaar_back' => 'aadhar_back',
        'trip_licence_front' => 'driving_licence_front',
        'trip_licence_back' => 'driving_licence_back',
    ];

    public static function canView(): bool
    {
        $admin = Auth::user();

        return $admin instanceof User && $admin->isAdmin() && $admin->canUseAdminLogin();
    }

    public static function kyc(User $customer): array
    {
        abort_unless(self::canView(), 403);
        $profile = CustomerKycProfile::find($customer->id);
        $evidence = $profile?->evidence ?? [];
        $photoLabels = [
            'masked_aadhaar' => 'Masked Aadhaar Front',
            'aadhaar_back' => 'Aadhaar Back',
            'licence_front' => 'Driving Licence Front',
            'licence_back' => 'Driving Licence Back',
        ];
        $tripLabels = [
            'trip_aadhaar_front' => 'Trip Aadhaar Front',
            'trip_aadhaar_back' => 'Trip Aadhaar Back',
            'trip_licence_front' => 'Trip Licence Front',
            'trip_licence_back' => 'Trip Licence Back',
        ];
        $photos = [];
        $photoActions = [];
        $missingPhotos = [];
        $editUrl = fn (string $slot): string => route('admin.customer-kyc.photo.update',
            ['user' => $customer->id, 'slot' => $slot], false);
        $url = fn (string $slot): string => route('admin.customer-kyc.file',
            ['user' => $customer->id, 'slot' => $slot], false);

        if ($profile?->method === 'manual') {
            foreach ($photoLabels as $slot => $label) {
                if (filled($evidence[$slot]['path'] ?? null)) {
                    $photos[$label] = $url($slot);
                    $photoActions[$label] = $editUrl($slot);
                } else {
                    $missingPhotos[$label] = $editUrl($slot);
                }
            }
        }
        foreach (self::LEGACY_FILES as $slot => $column) {
            $path = $customer->getAttribute($column);
            if (is_string($path) && preg_match('#\Aself-drive/(private-kyc|customer-documents)/'.$customer->id.'/[A-Za-z0-9_-]+\.(jpe?g|png|webp)\z#i', $path)) {
                $photos[$tripLabels[$slot]] = $url($slot);
                $photoActions[$tripLabels[$slot]] = $editUrl($slot);
            } elseif (blank($path) && $profile === null) {
                $missingPhotos[$tripLabels[$slot]] = $editUrl($slot);
            }
        }

        $digital = $profile?->method === 'digilocker';
        $details = [];
        if ($digital && $profile->state === 'verified') {
            if (isset($evidence['photo']['base64'])) {
                $photos['DigiLocker Photo'] = $url('digital_photo');
            }
            $gender = trim((string) ($evidence['gender'] ?? ''));
            $details = [
                'Address' => $evidence['address'] ?? null,
                'Gender' => match (strtoupper($gender)) {
                    'M' => 'Male', 'F' => 'Female', 'T', 'O' => 'Other', default => $gender,
                },
                'Aadhaar Number' => isset($evidence['aadhaar_last4']) ? 'XXXX XXXX '.$evidence['aadhaar_last4'] : null,
                'Driving Licence Number' => $evidence['licence_number']
                    ?? (isset($evidence['licence_last4']) ? '•••• '.$evidence['licence_last4'] : null),
            ];
        }

        return [
            'reviewHint' => $profile?->method === 'manual'
                ? match ($profile->state) {
                    'verified' => 'KYC has already been approved.',
                    'rejected' => 'KYC was rejected. Review a new submission after the customer resubmits.',
                    'pending_review' => count(\App\Http\Controllers\Api\V1\CustomerKycController::manualPhotos($customer)) === count(\App\Http\Controllers\Api\V1\CustomerKycController::SLOTS)
                        ? 'Check all four documents before selecting Approve KYC.'
                        : 'All four stored profile KYC photos are required before approval.',
                    default => 'Approval is available after manual KYC is submitted for review.',
                } : null,
            'source' => $digital ? 'DigiLocker' : (($profile?->method === 'manual' || $photos !== []) ? 'Photo Upload' : '—'),
            'status' => match (true) {
                $customer->isKycApproved() => 'Verified',
                $profile?->state === 'test_verified' => 'Sandbox Test',
                $profile?->state === 'pending_digital' => 'DigiLocker In Progress',
                $customer->kyc_status === User::KYC_VENDOR_REJECTED => 'Rejected',
                $customer->kyc_status === User::KYC_UPLOADED => 'Awaiting Review',
                $photos !== [] => 'Photos Uploaded',
                default => 'Not Submitted',
            },
            'photos' => $photos,
            'photoActions' => $photoActions,
            'missingPhotos' => $missingPhotos,
            'details' => $details,
        ];
    }

    public static function location(User $customer): ?array
    {
        abort_unless(self::canView(), 403);
        $position = \App\Http\Controllers\Api\V1\CustomerSupportLocationController::recentPosition($customer->id);
        if ($position !== null) {
            return [
                'booking' => null,
                'updated' => \Illuminate\Support\Carbon::createFromTimestamp($position['updated_at'], 'Asia/Kolkata')
                    ->format('d M Y, h:i:s A').' IST',
                'live' => true,
                'map' => 'https://www.google.com/maps/search/?api=1&query='
                    .rawurlencode($position['latitude'].','.$position['longitude']),
            ];
        }

        $sharing = fn ($query) => $query->where('location_sharing_enabled', true)
            ->whereNotNull('customer_live_location_updated_at')
            ->whereBetween('customer_live_lat', [-90, 90])
            ->whereBetween('customer_live_lng', [-180, 180])
            ->orderByDesc('customer_live_location_updated_at');

        $selfDrive = $sharing(SelfDriveBooking::query()->where('customer_id', $customer->id))
            ->cursor()->first(fn (SelfDriveBooking $booking): bool => $booking->canShareCustomerLiveLocation());
        $taxi = $sharing(Order::query()->where('user_id', $customer->id)
            ->whereRaw("LOWER(COALESCE(status, '')) NOT IN (?, ?, ?, ?, ?, ?, ?, ?)",
                ['completed', 'complete', 'closed', 'cancelled', 'canceled', 'rejected', 'vendor_rejected', 'failed']))
            ->first();
        $booking = $selfDrive;
        if ($taxi && (! $selfDrive || $taxi->customer_live_location_updated_at->gt($selfDrive->customer_live_location_updated_at))) {
            $booking = $taxi;
        }
        if (! $booking) {
            return null;
        }

        $updated = $booking->customer_live_location_updated_at;
        return [
            'booking' => $booking->booking_no,
            'updated' => $updated->copy()->timezone('Asia/Kolkata')->format('d M Y, h:i:s A').' IST',
            'live' => $updated->gte(now()->subSeconds(120)),
            'map' => 'https://www.google.com/maps/search/?api=1&query='
                .rawurlencode($booking->customer_live_lat.','.$booking->customer_live_lng),
        ];
    }
}
