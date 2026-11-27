<?php

namespace App\Services;

use App\Models\Order;
use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Support\Facades\DB;

class StaffBookingEdits
{
    public static function source(Order|SelfDriveBooking $booking): string
    {
        return $booking instanceof SelfDriveBooking ? 'self_drive' : 'order';
    }

    public static function details(Order|SelfDriveBooking $booking): array
    {
        $rental = $booking instanceof SelfDriveBooking;
        $extra = $rental ? [] : ($booking->extraOptions ?? []);
        $customer = $rental ? $booking->customer : $booking->user;
        $trip = $rental ? 'self_drive' : $booking->ride_type;
        $pickup = $rental ? $booking->pickup_location : $booking->cityFrom;
        $drop = $rental ? null : $booking->cityTo;
        $route = data_get($extra, 'trip_route') ?: data_get($extra, 'locations');
        if (!$route) {
            $route = array_values(array_filter([$pickup, $drop, in_array($trip, ['return', 'round_trip'], true) ? $pickup : null]));
        }
        $formatOrderTime = fn ($date, $time) => $date && $time ? substr((string) $date, 0, 10).' '.substr((string) $time, 0, 5) : null;

        return [
            'id' => $booking->id,
            'source' => self::source($booking),
            'number' => $rental ? $booking->booking_no : $booking->booking_number,
            'customer' => $customer?->only(['id', 'name', 'mobile', 'email']),
            'ride_type' => $trip === 'round_trip' ? 'return' : ($trip === 'airport_transfer' ? 'airport' : $trip),
            'status' => $booking->status,
            'payment_status' => $booking->payment_status,
            'created_at' => $booking->created_at?->format('Y-m-d H:i'),
            'pickup_at' => $rental ? $booking->start_datetime?->format('Y-m-d H:i') : $formatOrderTime($booking->date, $booking->time),
            'return_at' => $rental ? $booking->end_datetime?->format('Y-m-d H:i') : $formatOrderTime($booking->dateTo, $booking->endTime),
            'pickup' => $pickup, 'drop' => $drop,
            'pickup_address' => $rental ? $pickup : $booking->booking_from,
            'drop_address' => $rental ? null : $booking->booking_to,
            'route' => $route,
            'vehicle' => $rental ? $booking->vehicle?->display_name : ($booking->productName ?: $booking->taxi_type),
            'vehicle_id' => $booking->vehicle_id,
            'vehicle_number' => $booking->vehicle?->vehicle_number,
            'fare_type' => $extra['fare_type'] ?? null,
            'fare_id' => $extra['category_id'] ?? $extra['price_id'] ?? null,
            'fare_reason' => $rental ? $booking->staff_fare_override_reason : ($extra['fare_override_reason'] ?? null),
            'manual_rental_price' => $rental && (float) $booking->manual_price > 0 ? $booking->manual_price : null,
            'standard_rent' => $rental ? $booking->total_amount : null,
            'security_deposit' => $rental ? $booking->security_deposit : null,
            'total' => $rental ? $booking->payableAmount() : $booking->grand_total,
            'paid' => $booking->paid_amount,
            'balance' => $booking->remaining_amount,
            'notes' => $rental ? null : $booking->notes,
        ];
    }

    public static function canChangeTrip(Order|SelfDriveBooking $booking): bool
    {
        $stateAllowsEdit = $booking instanceof SelfDriveBooking
            ? $booking->status === SelfDriveBooking::STATUS_PENDING && $booking->booking_status === 'pending_payment'
            : in_array($booking->status, ['new', 'pending'], true) && !$booking->vehicle_id && !$booking->driver_id && !$booking->transporter_id;
        if (!$stateAllowsEdit || (float) $booking->paid_amount > 0 || $booking->payment_status !== 'pending') {
            return false;
        }
        $column = $booking instanceof SelfDriveBooking ? 'self_drive_booking_id' : 'order_id';

        return !DB::table('staff_booking_payment_links')->where($column, $booking->id)
            ->whereIn('status', ['creating', 'created', 'paid'])->exists();
    }

    public static function version(Order|SelfDriveBooking $booking): string
    {
        return hash('sha256', json_encode($booking->getAttributes(), JSON_THROW_ON_ERROR));
    }

    public static function record(Order|SelfDriveBooking $booking, User $actor, array $before, ?string $reason = null): void
    {
        $fields = [
            'status' => 'Booking status',
            'pickup_at' => 'Pickup time', 'return_at' => 'Return time', 'route' => 'Route',
            'pickup_address' => 'Pickup address', 'drop_address' => 'Drop address', 'vehicle' => 'Vehicle',
            'vehicle_id' => 'Vehicle ID', 'fare_type' => 'Fare type', 'total' => 'Total', 'notes' => 'Notes',
            'customer' => 'Customer', 'fare_reason' => 'Fare override reason', 'manual_rental_price' => 'Manual rent',
        ];
        $after = self::details($booking->fresh());
        $changes = [];
        foreach ($fields as $key => $name) {
            $format = fn ($value) => match ($key) {
                'customer' => $value ? $value['name'].' (#'.$value['id'].')' : '—',
                'route' => implode(' → ', (array) $value),
                'total' => number_format((float) $value, 2, '.', ''),
                default => filled($value) ? (string) $value : '—',
            };
            $old = $format($before[$key]);
            $new = $format($after[$key]);
            if ($old !== $new) $changes[] = "$name: $old → $new";
        }
        if ($changes) {
            if (filled($reason)) {
                $changes[] = 'Reason: '.$reason;
            }
            DB::table('staff_booking_edits')->insert([
                'booking_source' => self::source($booking), 'booking_id' => $booking->id,
                'staff_id' => $actor->id, 'staff_name' => $actor->name,
                'remarks' => implode("\n", $changes), 'created_at' => now(),
            ]);
        }
    }
}
