<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Order;
use App\Services\PartnerMarketplaceSchedule as Schedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * Posts a with-driver booking from the admin panel to the Taxi Sathi partner marketplace.
 * Writes the same partner_market_posts row the Taxi Sathi app creates for a vendor booking
 * post (kind = booking, quote pricing), then plans the normal in-app vendor alerts.
 */
class OrderTaxiSathiPoster
{
    /** Post statuses that mean the booking is still live in the marketplace. */
    private const FINISHED = ['cancelled', 'expired', 'closed'];

    public static function vendorOptions(): array
    {
        return DB::table('fleet_transporter_profiles')
            ->whereNull('deleted_at')->where('status', true)->where('verification_status', 'verified')
            ->orderBy('company_name')
            ->get(['id', 'company_name', 'contact_person', 'mobile'])
            ->mapWithKeys(fn ($v) => [$v->id => trim(($v->company_name ?: $v->contact_person ?: 'Vendor #' . $v->id) . ($v->mobile ? ' · ' . $v->mobile : ''))])
            ->all();
    }

    public static function defaultVendorId(): ?int
    {
        $id = (int) config('taxi_sathi_post.vendor_id');
        return $id > 0 && array_key_exists($id, self::vendorOptions()) ? $id : null;
    }

    /** @var array<int, object|null> per-request cache so list rows do not repeat queries */
    private static array $postCache = [];

    /** The live marketplace post for this booking, if any. */
    public static function activePost(Order $order, bool $fresh = false): ?object
    {
        $id = (int) ($order->partner_market_post_id ?? 0);
        if ($id <= 0) return null;
        if ($fresh || !array_key_exists($id, self::$postCache)) {
            self::$postCache[$id] = DB::table('partner_market_posts')->find($id);
        }
        $post = self::$postCache[$id];
        return $post && !in_array($post->status, self::FINISHED, true) ? $post : null;
    }

    public static function isPostable(Order $order): bool
    {
        return ($order->ride_type ?? null) !== 'self_drive';
    }

    /** Pre-filled values for the Post form. */
    public static function defaults(Order $order): array
    {
        $pickup = self::pickupAt($order);
        $roundTrip = $order->ride_type === 'return';
        $days = null;
        if ($roundTrip && $pickup && $order->dateTo) {
            try { $days = max(1, Schedule::days($pickup->toIso8601String(), Carbon::parse($order->dateTo)->endOfDay()->toIso8601String())); }
            catch (\Throwable) { $days = null; }
        }
        $address = $order->address;
        $typeLabel = ['one_way' => 'One Way', 'return' => 'Round Trip', 'local' => 'Local', 'airport' => 'Airport'][$order->ride_type] ?? null;

        return [
            'vendor_id' => self::defaultVendorId(),
            'trip_type' => $roundTrip ? 'round_trip' : 'one_way',
            'vehicle_class' => (string) ($order->productName ?: $order->taxi_type ?: ''),
            'pickup_city' => (string) ($order->cityFrom ?: $order->booking_from ?: ($address->pickup_address ?? '')),
            'drop_city' => (string) ($order->cityTo ?: $order->booking_to ?: ($address->drop_address ?? $order->cityFrom ?? '')),
            'pickup_at' => $pickup?->format('Y-m-d H:i'),
            'total_days' => $days,
            'asking_amount' => $order->partner_offer_amount !== null ? (float) $order->partner_offer_amount : null,
            'notes' => trim(($typeLabel && !in_array($order->ride_type, ['one_way', 'return'], true) ? $typeLabel . ' booking. ' : '') . ($order->partner_offer_notes ?? '')) ?: null,
            'whatsapp_groups' => false,
        ];
    }

    /**
     * Create the marketplace post. Returns the new post id.
     *
     * @param array{vendor_id:int|string,trip_type:string,vehicle_class:string,pickup_city:string,drop_city:string,pickup_at:string,total_days:?int,asking_amount:float|string,notes:?string,whatsapp_groups:?bool} $data
     */
    public static function post(Order $order, array $data, ?int $adminId): int
    {
        abort_unless(self::isPostable($order), 422, 'Only with-driver bookings can be posted to Taxi Sathi.');
        $vendorId = (int) ($data['vendor_id'] ?? 0);
        if (!array_key_exists($vendorId, self::vendorOptions())) {
            throw ValidationException::withMessages(['vendor_id' => 'Choose an active, verified vendor account.']);
        }

        $pickupAt = Carbon::parse($data['pickup_at'], config('app.timezone'));
        if (Schedule::pastMinute($pickupAt->toIso8601String())) {
            throw ValidationException::withMessages(['pickup_at' => 'Pickup time has passed. Choose the current or a future time.']);
        }
        $roundTrip = ($data['trip_type'] ?? 'one_way') === 'round_trip';
        $days = null; $returnAt = null;
        if ($roundTrip) {
            $days = (int) ($data['total_days'] ?? 0);
            try { $returnAt = Carbon::parse(Schedule::returnAt($pickupAt->toIso8601String(), $days)); }
            catch (\InvalidArgumentException $e) { throw ValidationException::withMessages(['total_days' => $e->getMessage()]); }
        }
        $amount = round((float) $data['asking_amount'], 2);
        if ($amount <= 0) throw ValidationException::withMessages(['asking_amount' => 'Enter the booking amount vendors will see.']);

        $pickup = self::place((string) $data['pickup_city'], true);
        $drop = self::place((string) $data['drop_city'], false);

        $postId = DB::transaction(function () use ($order, $data, $vendorId, $pickupAt, $roundTrip, $days, $returnAt, $amount, $pickup, $drop, $adminId) {
            $locked = Order::query()->whereKey($order->getKey())->lockForUpdate()->firstOrFail();
            if (self::activePost($locked, true)) {
                throw ValidationException::withMessages(['vendor_id' => 'This booking is already posted on Taxi Sathi (post #' . $locked->partner_market_post_id . ').']);
            }
            $hasCoords = $pickup['latitude'] !== null && $pickup['longitude'] !== null;
            $id = DB::table('partner_market_posts')->insertGetId([
                'transporter_profile_id' => $vendorId,
                'kind' => 'booking',
                'trip_type' => $roundTrip ? 'round_trip' : 'one_way',
                'vehicle_class' => mb_substr(trim((string) $data['vehicle_class']), 0, 80),
                'pickup_city' => mb_substr($pickup['label'], 0, 150),
                'drop_city' => mb_substr($drop['label'], 0, 150),
                'pickup_place_id' => $pickup['place_id'],
                'drop_place_id' => $drop['place_id'],
                'pickup_latitude' => $pickup['latitude'],
                'pickup_longitude' => $pickup['longitude'],
                'priority_until' => $hasCoords ? now()->addSeconds(max(0, (int) config('partner_market.priority_seconds', 60))) : null,
                'pickup_at' => $pickupAt->copy()->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                'total_days' => $roundTrip ? $days : null,
                'return_at' => $returnAt?->setTimezone(config('app.timezone'))->format('Y-m-d H:i:s'),
                'asking_amount' => $amount,
                'pricing_mode' => 'quote',
                'negotiable' => true,
                'inclusions' => json_encode([], JSON_THROW_ON_ERROR),
                'notes' => filled($data['notes'] ?? null) ? mb_substr((string) $data['notes'], 0, 2000) : null,
                'communication_mode' => 'chat_only',
                'vendor_commission' => 0, 'service_fee' => 0, 'vendor_payout' => 0,
                'secure_booking' => false,
                'availability_vehicle_id' => null,
                'drop_cities' => null,
                'status' => 'open',
                'revision' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $locked->forceFill([
                'partner_market_post_id' => $id,
                'partner_market_posted_at' => now(),
                'partner_market_posted_by' => $adminId,
            ])->saveQuietly();
            return $id;
        }, 3);

        // Same follow-up as a vendor booking post: in-app alerts to matching vendors.
        \App\Services\PartnerMarketplaceAlerts::safePlan($postId);
        if (!empty($data['whatsapp_groups'])) \App\Services\PartnerMarketplaceWhatsAppGroups::queue($postId, 'new');
        Log::info('Order posted to Taxi Sathi marketplace', ['order_id' => $order->getKey(), 'post_id' => $postId, 'admin_id' => $adminId]);

        return $postId;
    }

    private static function pickupAt(Order $order): ?Carbon
    {
        if (!$order->date) return null;
        try { return Carbon::parse(trim($order->date . ' ' . ($order->time ?? '')), config('app.timezone')); }
        catch (\Throwable) { return null; }
    }

    /**
     * Resolve a typed city to a Google place (label, id, coordinates) the same way the app does.
     * Falls back to the typed text if Google lookup is unavailable.
     */
    private static function place(string $text, bool $needCoords): array
    {
        $text = trim($text);
        if ($text === '') throw ValidationException::withMessages([$needCoords ? 'pickup_city' : 'drop_city' => 'Enter a city.']);
        try {
            $items = PartnerMarketplacePlaces::suggestions($text);
            $first = is_array($items) ? ($items[0] ?? null) : null;
            $placeId = is_array($first) ? ($first['place_id'] ?? null) : ($first->place_id ?? null);
            if ($placeId) {
                $place = PartnerMarketplacePlaces::details((string) $placeId);
                return ['label' => (string) ($place['label'] ?? $text), 'place_id' => (string) $placeId,
                    'latitude' => $place['latitude'] ?? null, 'longitude' => $place['longitude'] ?? null];
            }
        } catch (\Throwable $e) {
            Log::warning('Taxi Sathi post: place lookup failed', ['text' => $text, 'error' => $e->getMessage()]);
        }
        return ['label' => $text, 'place_id' => null, 'latitude' => null, 'longitude' => null];
    }
}
