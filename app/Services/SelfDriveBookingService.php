<?php

namespace App\Services;

use App\Models\SelfDriveBooking;
use App\Models\User;
use App\Models\Vehicle;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

class SelfDriveBookingService
{
    private const BOOKING_LOCK_SECONDS = 60;
    private const ONLINE_PAYMENT_METHODS = [
        'online',
        'razorpay',
        'razorpay_payment',
        'card',
        'upi',
    ];

    public function __construct(
        private readonly NotificationManagerService $notificationManagerService,
        private readonly SelfDriveAvailabilityService $availabilityService,
        private readonly SelfDrivePricingService $pricingService,
    ) {
    }

    /**
     * Stage a customer checkout or create an unpaid reservation for authorized staff.
     */
    public function create(array $data, ?User $authenticatedUser = null, bool $staffBooking = false, ?SelfDriveBooking $staffEdit = null): array
    {
        if (! Schema::hasTable('self_drive_bookings')) {
            return $this->failure('Self drive bookings table not found.', 500);
        }

        $customer = $authenticatedUser; // Never accept client-supplied identity for checkout.

        if (! $customer) {
            return $this->failure('Customer not found. Please login again.', 401);
        }

        if (! $staffBooking) {
            $this->updateCustomerProfile($customer, $data);
            $customer->refresh();
        }

        if (method_exists($customer, 'hasBasicDetails') && ! $customer->hasBasicDetails()) {
            $nextStep = method_exists($customer, 'nextRequiredStep')
                ? ($customer->nextRequiredStep() ?? 'complete_profile')
                : 'complete_profile';

            return $this->failure(
                'Please complete customer name and mobile number. Next step: ' . $nextStep,
                422
            );
        }

        try {
            [$start, $end] = $this->parseBookingDates($data, allowPast: $staffBooking);
        } catch (Throwable $exception) {
            return $this->failure($exception->getMessage(), 422);
        }

        $vehicleId = (int) ($data['vehicle_id'] ?? 0);

        if ($vehicleId <= 0) {
            return $this->failure('Vehicle is required.', 422);
        }

        $lockKey = $this->bookingLockKey($customer->id, $vehicleId, $start, $end);

        if (! Cache::add($lockKey, true, now()->addSeconds(self::BOOKING_LOCK_SECONDS))) {
            return $this->failure('Duplicate booking request detected. Please wait.', 429);
        }

        try {
            $result = DB::transaction(function () use (
                $data,
                $customer,
                $vehicleId,
                $start,
                $end,
                $staffBooking,
                $staffEdit
            ): array {
                /** @var Vehicle|null $vehicle */
                $vehicle = Vehicle::query()
                    ->with(['transporter'])
                    ->when(
                        method_exists(Vehicle::class, 'scopeAvailableForCustomer'),
                        fn (Builder $query) => $query->availableForCustomer()
                    )
                    ->lockForUpdate()
                    ->find($vehicleId);

                if (! $vehicle) {
                    return $this->failure('Vehicle not available.', 404);
                }

                if (! $this->isVehicleBookable($vehicle) || ($staffBooking && ! $vehicle->transporter?->status)) {
                    return $this->failure('Vehicle is currently inactive or not approved.', 422);
                }

                $availability = $this->availabilityService->check(array_merge(
                    $data,
                    [
                        'vehicle_id' => $vehicle->id,
                        'exclude_booking_id' => $staffEdit?->id,
                        'start_datetime' => $start->toDateTimeString(),
                        'end_datetime' => $end->toDateTimeString(),
                    ]
                ), allowPast: $staffBooking, lockConflicts: true);

                if (! ($availability['status'] ?? false)) {
                    return $availability;
                }

                $recent = $this->findRecentDuplicate(
                    customerId: $customer->id,
                    vehicleId: $vehicle->id,
                    start: $start,
                    end: $end
                );

                if ($recent && ! $staffBooking) {
                    return [
                        'status' => true,
                        'message' => 'Booking already submitted.',
                        'code' => 200,
                        'data' => $this->formatBooking($recent),
                    ];
                }

                try {
                    $pricing = $this->pricingService->calculate($vehicle, $start, $end, $data);
                } catch (Throwable $exception) {
                    return $this->failure($exception->getMessage(), 422);
                }
                $payment = $this->calculatePayment($pricing['payable_amount'], $data);
                $bookingNo = null; // Assigned only after captured payment.
                $documentStatus = $this->resolveDocumentStatus($customer);

                $bookingData = [
                    'booking_no' => $bookingNo,
                    'customer_id' => $customer->id,
                    'vehicle_id' => $vehicle->id,
                    'transporter_profile_id' => $vehicle->transporter_profile_id,
                    'pickup_location' => trim((string) ($data['pickup_location'] ?? '')),
                    'pickup_latitude' => $this->nullableFloat($data['pickup_latitude'] ?? null),
                    'pickup_longitude' => $this->nullableFloat($data['pickup_longitude'] ?? null),
                    'start_datetime' => $start,
                    'end_datetime' => $end,
                    'booked_hours' => $pricing['selected_hours'],
                    'hourly_price' => $pricing['hourly_price'],
                    'minimum_booking_hours' => $pricing['minimum_hours'],
                    'security_deposit' => $pricing['security_deposit'],
                    'total_days' => $pricing['total_days'],
                    'price_per_day' => $pricing['price_per_day'],
                    'total_amount' => $pricing['rent'],
                    'status' => SelfDriveBooking::STATUS_PENDING,
                    'booking_status' => 'pending_payment',
                    'vendor_confirmation_status' => 'pending',
                    'document_status' => $documentStatus,
                    'payment_type' => $payment['payment_type'],
                    'payment_status' => $payment['payment_status'],
                    'payment_method' => $payment['payment_method'],
                    'payment_reference' => $payment['payment_reference'],
                    'advance_amount' => $payment['advance_amount'],
                    'paid_amount' => $payment['paid_amount'],
                    'remaining_amount' => $payment['remaining_amount'],
                    'payment_completed_at' => $payment['payment_completed_at'],
                ];

                if ($staffBooking) {
                    // A staff member has already checked availability and accepted
                    // the customer's reservation. Do not ask for a second admin or
                    // vendor approval before the customer can complete KYC.
                    $bookingData = array_merge($bookingData, [
                        'status' => SelfDriveBooking::STATUS_CONFIRMED,
                        // Keep payment collection pending; confirmation here means
                        // availability approval, not a successful payment.
                        'booking_status' => 'pending_payment',
                        'vendor_confirmation_status' => 'confirmed',
                        'vendor_confirmed_at' => now(),
                        'booking_confirmed_at' => now(),
                    ]);
                }

                $bookingData = $this->withOptionalColumns($bookingData, [
                    'self_drive_vehicle_id' => $vehicle->id,
                    'customer_pickup_required' => ($data['booking_type'] ?? 'car') === 'car',
                    'customer_name' => $data['customer_name'] ?? $customer->name,
                    'customer_mobile' => $data['customer_mobile']
                        ?? $data['mobile']
                        ?? $customer->mobile,
                    'customer_email' => $data['customer_email']
                        ?? $data['email']
                        ?? $customer->email,
                    'free_km' => $data['free_km'] ?? $vehicle->free_km ?? 0,
                    'extra_hour_rate' => $data['extra_hour_rate']
                        ?? $vehicle->extra_hour_rate
                        ?? $pricing['hourly_price'],
                    'extra_km_rate' => $data['extra_km_rate']
                        ?? $vehicle->extra_km_rate
                        ?? 0,
                    'unlimited_kms' => $this->booleanValue(
                        $data['unlimited_kms']
                        ?? $data['unlimited_km_selected']
                        ?? false
                    ),
                    'unlimited_km_selected' => $this->booleanValue(
                        $data['unlimited_km_selected']
                        ?? $data['unlimited_kms']
                        ?? false
                    ),
                    'special_request_total' => $this->money(
                        $data['special_request_total'] ?? 0
                    ),
                    'extra_service_amount' => $this->money(
                        $data['extra_service_amount'] ?? 0
                    ),
                    'toll_amount' => $this->money($data['toll_amount'] ?? 0),
                    'parking_amount' => $this->money($data['parking_amount'] ?? 0),
                    'government_tax_amount' => $this->money(
                        $data['government_tax_amount'] ?? 0
                    ),
                    'permit_tax_amount' => $this->money(
                        $data['permit_tax_amount'] ?? 0
                    ),
                ]);

                /** @var SelfDriveBooking $booking */
                $booking = $staffEdit ?? new SelfDriveBooking();
                if ($staffBooking && $staffEdit) {
                    unset($bookingData['booking_no']);
                    $bookingData['manual_price'] = 0;
                    $bookingData['final_amount'] = 0;
                    $bookingData['staff_fare_override_reason'] = null;
                    $changeVehicle = (int) $booking->vehicle_id !== (int) $vehicle->id;
                    $booking->forceFill($bookingData);
                    if ($changeVehicle) {
                        // A still-unpaid reservation uses the replacement vehicle's payout terms.
                        $booking->partner_payout_terms = $vehicle->partnerPayoutTerms();
                    }
                    $booking->syncVehicleData();
                    $booking->syncDuration();
                    $booking->syncPayment();
                    $booking->saveQuietly();
                    return ['status' => true, 'code' => 200, 'data' => ['id' => $booking->id]];
                }
                $booking->forceFill($bookingData);
                if ($staffBooking) {
                    // The staff payment link is reconciled against this unpaid reservation.
                    $booking->save();
                    return [
                        'status' => true, 'code' => 201,
                        'data' => ['id' => $booking->id],
                    ];
                }

                $checkout = app(BookingPaymentCheckoutService::class)->stage(
                    $customer->id, 'self_drive', ['attributes' => $booking->getAttributes()],
                    (float) $pricing['payable_amount'], $payment['payment_type'],
                    $payment['payment_type'] === 'full'
                        ? (float) $pricing['payable_amount']
                        : min(500.00, (float) $pricing['payable_amount'])
                );
                $booking->id = -(int) $checkout->id;
                $booking->setRelation('vehicle', $vehicle);
                $booking->setRelation('customer', $customer);

                return [
                    'status' => true,
                    'message' => 'Payment checkout ready. Booking will be created after verified payment.',
                    'code' => 201,
                    'data' => array_merge($this->formatBooking($booking), [
                        'booking_created' => false,
                        'checkout_id' => $checkout->id,
                        'payment_amount' => (float) $checkout->amount,
                        'selected_hours' => $pricing['selected_hours'],
                        'chargeable_hours' => $pricing['chargeable_hours'],
                        'estimated_rent' => $pricing['rent'],
                        'payable_amount' => $pricing['payable_amount'],
                        'customer' => method_exists($customer, 'customerProfileData')
                            ? $customer->customerProfileData()
                            : $customer->only(['id', 'name', 'mobile', 'email']),
                        'next_required_step' => $this->nextRequiredStep($customer),
                    ]),
                ];
            }, 3);

            return $result;
        } catch (Throwable $exception) {
            if ($staffBooking) {
                throw $exception;
            }

            Log::error('Self drive booking creation failed.', [
                'customer_id' => $customer->id,
                'vehicle_id' => $vehicleId,
                'message' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);

            return $this->failure(
                'Unable to create self drive booking. Please try again.',
                500,
                $exception
            );
        } finally {
            Cache::forget($lockKey);
        }
    }

    public function checkAvailability(array $data): array
    {
        $availability = $this->availabilityService->check($data);
        if (! ($availability['status'] ?? false)) {
            return $availability;
        }

        $vehicle = Vehicle::query()->find((int) $data['vehicle_id']);
        if (! $vehicle) {
            return $this->failure('Vehicle not available.', 404);
        }

        try {
            [$start, $end] = $this->availabilityService->dateRange($data);
            $pricing = $this->pricingService->calculate($vehicle, $start, $end);
        } catch (\InvalidArgumentException $exception) {
            return $this->failure($exception->getMessage(), 422);
        }

        // Quote the same base rent that booking creation uses. The dates in
        // availability still refer to the requested slot, not the billing floor.
        $availability['data'] = array_merge($availability['data'], [
            'estimated_rent' => $pricing['rent'],
            'security_deposit' => $pricing['security_deposit'],
            'payable_amount' => $pricing['payable_amount'],
        ]);

        return $availability;
    }

    public function pendingBooking(array $data, ?User $authenticatedUser = null): array
    {
        if (! $authenticatedUser) {
            return $this->failure('Unauthenticated.', 401);
        }
        $query = SelfDriveBooking::query()
            ->with(['vehicle', 'customer'])
            ->where('customer_id', $authenticatedUser->id)
            ->whereNotIn('booking_status', ['completed', 'cancelled', 'rejected']);

        $booking = $query->latest('id')->first();

        return [
            'status' => true,
            'message' => 'Pending booking loaded.',
            'code' => 200,
            'data' => $booking ? $this->formatBooking($booking) : null,
        ];
    }

    public function details(int|string $bookingId, ?User $customer = null): array
    {
        if (! $customer) {
            return $this->failure('Unauthenticated.', 401);
        }

        $booking = $this->findBooking($bookingId);

        if (! $booking) {
            return $this->failure('Self drive booking not found.', 404);
        }

        if ($customer && (int) $booking->customer_id !== (int) $customer->id) {
            return $this->failure('Self drive booking not found.', 404);
        }

        $data = $this->formatBooking($booking);
        $gallery = $booking->vehicle?->gallery_images ?? [];
        $data['vehicle_gallery_images'] = $gallery;
        $data['vehicle_image'] = $gallery[0]['url'] ?? $data['vehicle_image'];

        return [
            'status' => true,
            'message' => 'Self drive booking details loaded.',
            'code' => 200,
            'data' => $data,
        ];
    }

    public function vendorConfirm(int|string $bookingId, User $actor): array
    {
        try {
            $acceptedNow = false;
            $booking = DB::transaction(function () use ($bookingId, $actor, &$acceptedNow): ?SelfDriveBooking {
                $acceptedNow = false;
                $vehicleId = SelfDriveBooking::query()->whereKey($bookingId)->value('vehicle_id');
                if ($vehicleId) {
                    // Match checkout's vehicle-first lock order.
                    Vehicle::query()->whereKey($vehicleId)->lockForUpdate()->first();
                }
                $booking = SelfDriveBooking::query()
                    ->lockForUpdate()
                    ->find($bookingId);

                if (! $booking) {
                    return null;
                }

                $vendorId = $booking->transporter_profile_id
                    ? $booking->transporter?->user_id
                    : $booking->vehicle?->user_id;
                if (! $actor->canUseAdminLogin()
                    && ((int) $vendorId !== (int) $actor->id || ! $actor->canUseTransporterLogin())) {
                    return null;
                }

                if ($booking->booking_status === 'pending_payment') {
                    throw new \RuntimeException('Confirm the payment before approving this booking.');
                }

                if (in_array($booking->vendor_confirmation_status, ['confirmed'], true)) {
                    return $booking;
                }

                if ($booking->isTerminal() || in_array($booking->booking_status, ['pending_payment', 'payment_pending'], true)) {
                    throw new \RuntimeException('This booking cannot be confirmed.');
                }

                if (CustomerSelfDriveHandover::required($booking)
                    && ((int) $booking->vehicle_id !== (int) $vehicleId
                        || ! $booking->vehicle
                        || ! $this->isVehicleBookable($booking->vehicle)
                        || (float) $booking->paid_amount <= 0
                        || ! in_array($booking->payment_status, ['paid', 'partial'], true)
                        || ! $booking->start_datetime || ! $booking->end_datetime
                        || $booking->end_datetime->isPast()
                        || ! $this->availabilityService->isAvailable(
                            (int) $booking->vehicle_id, $booking->start_datetime,
                            $booking->end_datetime, (int) $booking->id
                        ))) {
                    throw new \RuntimeException('This car is no longer available for the booked dates.');
                }

                $customer = User::query()->find($booking->customer_id);
                $approved = $customer && method_exists($customer, 'isKycApproved')
                    ? $customer->isKycApproved()
                    : false;
                $complete = $customer && method_exists($customer, 'hasCompleteKyc')
                    ? $customer->hasCompleteKyc()
                    : false;

                $booking->forceFill([
                    'vendor_confirmation_status' => 'confirmed',
                    'vendor_confirmed_at' => now(),
                    'status' => SelfDriveBooking::STATUS_CONFIRMED,
                    'booking_status' => 'confirmed',
                    'document_status' => $approved
                        ? 'approved'
                        : ($complete ? 'under_verification' : 'not_uploaded'),
                    'booking_confirmed_at' => now(),
                ])->save();

                $acceptedNow = true;
                return $booking->fresh(['vehicle', 'customer']);
            }, 3);

            if (! $booking) {
                return $this->failure('Booking not found.', 404);
            }

            if ($acceptedNow) {
                $this->notifyBookingEvent('self_drive_vendor_confirmed', $booking);
            }

            return [
                'status' => true,
                'message' => 'Booking accepted.',
                'code' => 200,
                'data' => ['id' => $booking->id, 'vendor_confirmation_status' => 'confirmed'],
            ];
        } catch (Throwable $exception) {
            return $this->failure($exception->getMessage(), 422, $exception);
        }
    }

    public function vendorReject(int|string $bookingId, ?string $reason = null): array
    {
        try {
            $booking = DB::transaction(function () use ($bookingId, $reason): ?SelfDriveBooking {
                $booking = SelfDriveBooking::query()
                    ->lockForUpdate()
                    ->find($bookingId);

                if (! $booking) {
                    return null;
                }

                if (in_array($booking->booking_status, ['running', 'completed'], true)) {
                    throw new \RuntimeException('Running or completed booking cannot be rejected.');
                }

                $booking->forceFill([
                    'vendor_confirmation_status' => 'rejected',
                    'vendor_rejected_at' => now(),
                    'vendor_rejection_reason' => trim((string) ($reason ?: 'Rejected by vendor')),
                    'status' => SelfDriveBooking::STATUS_REJECTED,
                    'booking_status' => 'rejected',
                ])->save();

                return $booking->fresh(['vehicle', 'customer']);
            }, 3);

            if (! $booking) {
                return $this->failure('Booking not found.', 404);
            }

            $this->notifyBookingEvent('self_drive_vendor_rejected', $booking, [
                'reason' => $booking->vendor_rejection_reason,
            ]);

            return [
                'status' => true,
                'message' => 'Booking rejected by vendor.',
                'code' => 200,
                'data' => CustomerSelfDriveHandover::required($booking)
                    ? ['id' => $booking->id, 'vendor_confirmation_status' => 'rejected']
                    : $this->formatBooking($booking),
            ];
        } catch (Throwable $exception) {
            return $this->failure($exception->getMessage(), 422, $exception);
        }
    }

    public function createRazorpayOrder(int|string $bookingId): array
    {
        $customer = request()->user();
        if (! $customer) {
            return $this->failure('Unauthenticated.', 401);
        }
        $request = \Illuminate\Http\Request::create('/payment/razorpay-order', 'POST', [
            'booking_id' => $bookingId, 'booking_source' => 'self_drive', 'payment_type' => 'remaining',
        ]);
        $request->setUserResolver(fn () => $customer);
        $response = app(\App\Http\Controllers\Api\V1\PaymentController::class)->razorpayOrder($request);
        $result = $response->getData(true);
        $result['code'] = $response->getStatusCode();
        return $result;
    }

    public function verifyRazorpayPayment(int|string $bookingId, array $data): array
    {
        $customer = request()->user();
        if (! $customer) {
            return $this->failure('Unauthenticated.', 401);
        }
        $request = \Illuminate\Http\Request::create('/payment/verify', 'POST', array_merge($data, [
            'booking_id' => $bookingId, 'booking_source' => 'self_drive',
        ]));
        $request->setUserResolver(fn () => $customer);
        $response = app(\App\Http\Controllers\Api\V1\PaymentController::class)->verify($request);
        $result = $response->getData(true);
        $result['code'] = $response->getStatusCode();
        return $result;
    }

    public function cancel(
        int|string $bookingId,
        ?User $customer = null,
        ?string $reason = null
    ): array {
        try {
            $booking = DB::transaction(function () use ($bookingId, $customer, $reason): ?SelfDriveBooking {
                $booking = SelfDriveBooking::query()->lockForUpdate()->find($bookingId);

                if (! $booking) {
                    return null;
                }

                if ($customer && (int) $booking->customer_id !== (int) $customer->id) {
                    throw new \RuntimeException('You are not allowed to cancel this booking.');
                }

                if (in_array($booking->booking_status, ['running', 'completed', 'cancelled'], true)) {
                    throw new \RuntimeException('This booking cannot be cancelled.');
                }

                $updates = [
                    'status' => SelfDriveBooking::STATUS_CANCELLED,
                    'booking_status' => 'cancelled',
                ];

                if (Schema::hasColumn('self_drive_bookings', 'cancellation_reason')) {
                    $updates['cancellation_reason'] = trim((string) ($reason ?: 'Cancelled by customer'));
                }

                if (Schema::hasColumn('self_drive_bookings', 'cancelled_at')) {
                    $updates['cancelled_at'] = now();
                }

                $booking->forceFill($updates)->save();

                return $booking->fresh(['vehicle', 'customer']);
            }, 3);

            if (! $booking) {
                return $this->failure('Booking not found.', 404);
            }

            $this->notifyBookingEvent('self_drive_booking_cancelled', $booking, [
                'reason' => $reason,
            ]);

            return [
                'status' => true,
                'message' => 'Booking cancelled successfully.',
                'code' => 200,
                'data' => $this->formatBooking($booking),
            ];
        } catch (Throwable $exception) {
            return $this->failure($exception->getMessage(), 422, $exception);
        }
    }

    /**
     * Send a lifecycle notification for controller-managed self-drive events.
     * Notification failure is logged internally and never breaks the API flow.
     */
    public function notifyLifecycleEvent(
        int|string $bookingId,
        string $event,
        array $payload = []
    ): void {
        $booking = $this->findBooking($bookingId);

        if (! $booking) {
            Log::warning('Self drive lifecycle notification skipped: booking not found.', [
                'booking_id' => $bookingId,
                'event' => $event,
            ]);

            return;
        }

        $this->notifyBookingEvent($event, $booking, $payload);
    }

    public function isAvailable(
        int $vehicleId,
        Carbon $start,
        Carbon $end,
        ?int $ignoreBookingId = null
    ): bool {
        return $this->availabilityService->isAvailable(
            vehicleId: $vehicleId,
            start: $start,
            end: $end,
            excludeBookingId: $ignoreBookingId
        );
    }

    public function findBooking(int|string $bookingId): ?SelfDriveBooking
    {
        if ($bookingId === '' || $bookingId === null) {
            return null;
        }

        return SelfDriveBooking::query()
            ->with(['vehicle', 'customer', 'transporter'])
            ->where(function (Builder $query) use ($bookingId): void {
                if (is_numeric($bookingId)) {
                    $query->whereKey((int) $bookingId);
                }

                $query->orWhere('booking_no', (string) $bookingId);
            })
            ->first();
    }

    private function parseBookingDates(array $data, bool $allowPast = false): array
    {
        $startDate = trim((string) ($data['start_date'] ?? ''));
        $startTime = trim((string) ($data['start_time'] ?? ''));
        $endDate = trim((string) ($data['end_date'] ?? ''));
        $endTime = trim((string) ($data['end_time'] ?? ''));

        if ($startDate === '' || $startTime === '' || $endDate === '' || $endTime === '') {
            throw new \InvalidArgumentException('Start and end date/time are required.');
        }

        $start = Carbon::parse($startDate . ' ' . $startTime);
        $end = Carbon::parse($endDate . ' ' . $endTime);

        if ($end->lessThanOrEqualTo($start)) {
            throw new \InvalidArgumentException('End date and time must be after start date and time.');
        }

        if (!$allowPast && $start->lessThan(now()->subMinutes(5))) {
            throw new \InvalidArgumentException('Start date and time cannot be in the past.');
        }

        return [$start, $end];
    }

    private function calculatePayment(float $payableAmount, array $data): array
    {
        $paymentType = strtolower(trim((string) ($data['payment_type'] ?? 'advance')));
        $paymentType = in_array($paymentType, ['advance', 'full'], true)
            ? $paymentType
            : 'advance';

        // A requested amount, reference or method is never proof of payment.
        $method = 'razorpay';
        $paid = 0.0;
        $remaining = round($payableAmount, 2);

        return [
            'payment_type' => $paymentType,
            'payment_method' => $method,
            'payment_reference' => null,
            'payment_status' => $remaining <= 0 && $paid > 0
                ? 'paid'
                : ($paid > 0 ? 'partial' : 'pending'),
            'advance_amount' => $paymentType === 'advance' ? $paid : 0,
            'paid_amount' => $paid,
            'remaining_amount' => $remaining,
            'payment_completed_at' => $remaining <= 0 && $paid > 0 ? now() : null,
        ];
    }

    private function resolveCustomer(array $data, ?User $authenticatedUser = null): ?User
    {
        if ($authenticatedUser) {
            return $authenticatedUser;
        }

        if (! empty($data['customer_id'])) {
            return User::query()->find((int) $data['customer_id']);
        }

        $mobile = $this->normalizeMobile(
            $data['customer_mobile'] ?? $data['mobile'] ?? null
        );

        if ($mobile !== '') {
            return User::query()->where('mobile', $mobile)->first();
        }

        return null;
    }

    private function updateCustomerProfile(User $customer, array $data): void
    {
        $updates = array_filter([
            'name' => $data['customer_name'] ?? $data['name'] ?? null,
            'mobile' => $this->normalizeMobile(
                $data['customer_mobile'] ?? $data['mobile'] ?? null
            ) ?: null,
            'email' => $data['customer_email'] ?? $data['email'] ?? null,
        ], static fn ($value) => $value !== null && trim((string) $value) !== '');

        if ($updates !== []) {
            $customer->fill($updates)->save();
        }
    }

    private function resolveDocumentStatus(User $customer): string
    {
        if (method_exists($customer, 'isKycApproved') && $customer->isKycApproved()) {
            return 'approved';
        }

        if (method_exists($customer, 'hasCompleteKyc') && $customer->hasCompleteKyc()) {
            return 'under_verification';
        }

        return 'not_uploaded';
    }

    private function nextRequiredStep(User $customer): ?string
    {
        if (method_exists($customer, 'isKycApproved') && $customer->isKycApproved()) {
            return null;
        }

        return method_exists($customer, 'nextRequiredStep')
            ? $customer->nextRequiredStep()
            : 'complete_kyc';
    }

    private function isVehicleBookable(Vehicle $vehicle): bool
    {
        if (isset($vehicle->is_active) && ! (bool) $vehicle->is_active) {
            return false;
        }

        $status = strtolower(trim((string) ($vehicle->verification_status ?? 'approved')));

        return ! in_array($status, ['rejected', 'blocked', 'suspended', 'inactive'], true);
    }

    private function findRecentDuplicate(
        int $customerId,
        int $vehicleId,
        Carbon $start,
        Carbon $end
    ): ?SelfDriveBooking {
        return SelfDriveBooking::query()
            ->where('customer_id', $customerId)
            ->where('vehicle_id', $vehicleId)
            ->where('start_datetime', $start)
            ->where('end_datetime', $end)
            ->where('created_at', '>=', now()->subSeconds(self::BOOKING_LOCK_SECONDS))
            ->latest('id')
            ->first();
    }

    private function bookingLockKey(
        int $customerId,
        int $vehicleId,
        Carbon $start,
        Carbon $end
    ): string {
        return 'self_drive_booking_lock:' . hash('sha256', implode('|', [
            $customerId,
            $vehicleId,
            $start->format('Y-m-d H:i:s'),
            $end->format('Y-m-d H:i:s'),
        ]));
    }

    private function generateBookingNumber(): string
    {
        do {
            $bookingNo = 'SD' . now()->format('ymdHis') . strtoupper(Str::random(4));
        } while (SelfDriveBooking::query()->where('booking_no', $bookingNo)->exists());

        return $bookingNo;
    }

    private function withOptionalColumns(array $base, array $optional): array
    {
        foreach ($optional as $column => $value) {
            if (Schema::hasColumn('self_drive_bookings', $column)) {
                $base[$column] = $value;
            }
        }

        return $base;
    }

    private function formatBooking(SelfDriveBooking $booking): array
    {
        $booking->loadMissing(['vehicle', 'customer']);
        $vehicle = $booking->vehicle;
        $customer = $booking->customer;
        $vehicleName = trim(
            (string) ($vehicle?->car_company_name ?? '') . ' ' .
            (string) ($vehicle?->model_name ?? '')
        );

        $data = [
            'booking_id' => $booking->id,
            'id' => $booking->id,
            'booking_no' => $booking->booking_no,
            'customer_id' => $booking->customer_id,
            'vehicle_id' => $booking->vehicle_id,
            'transporter_profile_id' => $booking->transporter_profile_id,
            'vehicle_name' => $vehicleName !== '' ? $vehicleName : 'Self Drive Car',
            'vehicle_image' => $vehicle?->front_image_url ?? $vehicle?->front_image,
            'pickup_location' => $booking->pickup_location,
            'pickup_latitude' => $booking->pickup_latitude,
            'pickup_longitude' => $booking->pickup_longitude,
            'start_datetime' => optional($booking->start_datetime)->toDateTimeString(),
            'end_datetime' => optional($booking->end_datetime)->toDateTimeString(),
            'booked_hours' => (int) $booking->booked_hours,
            'selected_hours' => (int) $booking->booked_hours,
            'chargeable_hours' => max((int) $booking->booked_hours, (int) $booking->minimum_booking_hours),
            'minimum_booking_hours' => (int) $booking->minimum_booking_hours,
            'hourly_price' => (float) $booking->hourly_price,
            'total_days' => (int) $booking->total_days,
            'price_per_day' => (float) $booking->price_per_day,
            'total_amount' => (float) $booking->total_amount,
            'security_deposit' => (float) $booking->security_deposit,
            'payable_amount' => round(
                (float) $booking->total_amount + (float) $booking->security_deposit,
                2
            ),
            'advance_amount' => (float) $booking->advance_amount,
            'paid_amount' => (float) $booking->paid_amount,
            'remaining_amount' => (float) $booking->remaining_amount,
            'payment_type' => $booking->payment_type,
            'payment_method' => $booking->payment_method,
            'payment_status' => $booking->payment_status,
            'payment_reference' => $booking->payment_reference,
            'status' => $booking->status,
            'booking_status' => $booking->booking_status,
            'live_location_eligible' => $booking->canShareCustomerLiveLocation(),
            'live_location_state' => $booking->customerLiveLocationState(),
            'vendor_confirmation_status' => $booking->vendor_confirmation_status,
            'document_status' => $booking->document_status,
            'created_at' => optional($booking->created_at)->toDateTimeString(),
            'updated_at' => optional($booking->updated_at)->toDateTimeString(),
            'customer' => $customer
                ? [
                    'id' => $customer->id,
                    'name' => $customer->name,
                    'mobile' => $customer->mobile,
                    'email' => $customer->email,
                ]
                : null,
        ];

        if (CustomerSelfDriveHandover::required($booking)) {
            $approved = CustomerSelfDriveHandover::kycApproved($booking, $customer);
            $data['customer_pickup_required'] = true;
            $data['pickup_location_available'] = $approved;
            $data['can_customer_pickup'] = CustomerSelfDriveHandover::canPickup($booking, $customer);
            $data['can_upload_pickup_photos'] = $data['can_customer_pickup'];
            $data['pickup_images_uploaded'] = CustomerSelfDriveHandover::hasPickupPhotos($booking);
            $data['trip_started'] = $booking->isRunning();

            $data['can_customer_pickup'] = CustomerSelfDriveHandover::canPickup($booking, $customer);
            $data['can_upload_pickup_photos'] = CustomerSelfDriveHandover::canPickup($booking, $customer);
            $data['pickup_images_uploaded'] = CustomerSelfDriveHandover::hasPickupPhotos($booking);
            $data['trip_started'] = $booking->isRunning();

            if (! $approved) {
                $data['pickup_location'] = $data['pickup_latitude'] = $data['pickup_longitude'] = null;
            }
        }

        if (CustomerSelfDriveHandover::documentsUnlocked($booking)) {
            $data['vehicle_number'] = $vehicle?->vehicle_number;
        }

        foreach ([
            'actual_hours',
            'actual_km',
            'extra_hours',
            'extra_km',
            'extra_hour_amount',
            'extra_km_amount',
            'damage_amount',
            'fuel_charge',
            'cleaning_charge',
            'late_return_charge',
            'other_charge',
            'final_amount',
            'refund_amount',
            'balance_due',
            'settlement_status',
            'refund_status',
            'refund_reference',
        ] as $field) {
            if ($booking->getAttribute($field) !== null) {
                $data[$field] = is_numeric($booking->getAttribute($field))
                    ? (float) $booking->getAttribute($field)
                    : $booking->getAttribute($field);
            }
        }

        return $data;
    }

    public function notifyVerifiedCreation(SelfDriveBooking $booking, bool $includeCustomer = true): void
    {
        if ((float) $booking->paid_amount <= 0) {
            return;
        }

        $this->sendBookingReceivedWhatsApp($booking, $includeCustomer);
        $this->notifyBookingEvent('self_drive_booking_created', $booking);
    }

    private function sendBookingReceivedWhatsApp(SelfDriveBooking $booking, bool $includeCustomer): void
    {
        try {
            $booking->loadMissing(['customer', 'vehicle', 'transporter']);
            $vehicle = $booking->vehicle;
            // The saved booking assignment takes precedence over later fleet changes.
            $partner = $booking->transporter_profile_id
                ? $booking->transporter
                : $vehicle?->transporter;
            $partnerUser = $partner?->user;
            if (! $booking->transporter_profile_id && ! $vehicle?->transporter_profile_id) {
                $partnerUser ??= $vehicle?->user;
            }

            $start = $booking->start_datetime;
            $end = $booking->end_datetime;
            $pickup = $booking->pickup_location ?: $booking->delivery_address;
            $rent = number_format($booking->effectiveRentalAmount(), 2, '.', '');
            $vendorMobile = trim((string) $partner?->mobile) ?: trim((string) $partnerUser?->mobile);
            $result = WhatsAppService::dispatchEvent('selfdrive.booking.received', [
                'booking_id' => (string) ($booking->booking_no ?: $booking->id),
                'customer_name' => $booking->customer?->name ?: 'Customer',
                'customer_mobile' => $includeCustomer ? $booking->customer?->mobile : null,
                'vendor_name' => $partner?->company_name ?: ($partnerUser?->name ?: 'Vehicle Partner'),
                'vendor_mobile' => $vendorMobile,
                'vehicle_name' => $vehicle?->display_name ?: 'Self Drive Vehicle',
                'pickup_location' => $pickup,
                'pickup' => $pickup,
                'pickup_datetime' => $start?->format('d F Y, h:i A'),
                'return_datetime' => $end?->format('d F Y, h:i A'),
                'start_date' => $start?->format('d M Y'),
                'start_time' => $start?->format('h:i A'),
                'end_date' => $end?->format('d M Y'),
                'end_time' => $end?->format('h:i A'),
                'total_amount' => $rent,
                'rental_amount' => $rent,
                'security_deposit' => number_format((float) $booking->security_deposit, 2, '.', ''),
                'payment_status' => ucfirst((string) $booking->payment_status),
            ]);

            Log::log(($result['status'] ?? false) ? 'info' : 'warning', 'Self Drive booking received WhatsApp dispatch.', [
                'booking_id' => $booking->id,
                'booking_no' => $booking->booking_no,
                'vendor_contact_present' => $vendorMobile !== '',
                'error' => $result['error'] ?? null,
                'recipients' => array_map(static fn (array $recipient): array => array_intersect_key(
                    $recipient, array_flip(['type', 'template_name', 'status', 'message_id', 'error'])
                ), $result['results'] ?? []),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Self Drive booking received WhatsApp dispatch failed.', [
                'booking_id' => $booking->id,
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function notifyBookingEvent(
        string $event,
        SelfDriveBooking $booking,
        array $extraPayload = [],
        ?User $knownCustomer = null
    ): void {
        try {
            $customer = $knownCustomer ?: $booking->customer ?: User::query()->find($booking->customer_id);
            $channels = [];
            $recipients = [];

            if ($customer) {
                $channels[] = 'database';
                $recipients['database'] = $customer;
            }

            $mobile = $this->normalizeMobile($customer?->mobile);
            if ($mobile !== '' && $event !== 'self_drive_booking_created') {
                $channels[] = 'whatsapp';
                $recipients['whatsapp'] = $mobile;
            }

            if (filled($customer?->email)) {
                $channels[] = 'email';
                $recipients['email'] = $customer->email;
            }

            $deviceToken = $this->resolveDeviceToken($customer);
            if ($deviceToken) {
                $channels[] = 'push';
                $recipients['push'] = $deviceToken;
            }

            if ($channels === []) {
                return;
            }

            [$subject, $message] = $this->notificationContent($event, $booking, $extraPayload);

            $this->notificationManagerService->send(
                event: $event,
                channels: array_values(array_unique($channels)),
                recipients: $recipients,
                message: $message,
                subject: $subject,
                payload: array_merge([
                    'type' => $event,
                    'service_type' => 'self_drive',
                    'booking_id' => $booking->id,
                    'booking_no' => $booking->booking_no,
                    'booking_status' => $booking->booking_status,
                    'vehicle_id' => $booking->vehicle_id,
                    'start_datetime' => optional($booking->start_datetime)->toDateTimeString(),
                    'end_datetime' => optional($booking->end_datetime)->toDateTimeString(),
                ], $extraPayload),
                notifiable: $customer
            );
        } catch (Throwable $exception) {
            Log::error('Self drive booking notification failed.', [
                'event' => $event,
                'booking_id' => $booking->id,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    private function notificationContent(
        string $event,
        SelfDriveBooking $booking,
        array $payload
    ): array {
        $bookingNo = (string) $booking->booking_no;
        $reason = trim((string) ($payload['reason'] ?? ''));
        $otp = trim((string) ($payload['otp'] ?? ''));
        $amount = number_format((float) ($payload['amount'] ?? 0), 2, '.', '');

        return match ($event) {
            'self_drive_booking_created' => [
                'Self Drive Booking Received',
                "Your self drive booking {$bookingNo} has been received and is awaiting vehicle partner confirmation.",
            ],
            'self_drive_vendor_confirmed' => [
                'Self Drive Booking Confirmed',
                "Your Self Drive booking {$bookingNo} has been accepted. Open the Dura Cabs app to see the next step.",
            ],
            'self_drive_vendor_rejected' => [
                'Self Drive Booking Update',
                "Your booking {$bookingNo} was not accepted. Reason: " . ($reason !== '' ? $reason : 'Vehicle unavailable'),
            ],
            'self_drive_payment_succeeded' => [
                'Payment Successful',
                "Payment for self drive booking {$bookingNo} was successful.",
            ],
            'self_drive_payment_failed' => [
                'Payment Failed',
                "Payment for self drive booking {$bookingNo} failed. " . ($reason !== '' ? "Reason: {$reason}" : 'Please try again.'),
            ],
            'self_drive_kyc_approved' => [
                'Documents Approved',
                "Your documents for booking {$bookingNo} have been approved.",
            ],
            'self_drive_kyc_rejected' => [
                'Documents Rejected',
                "Your documents for booking {$bookingNo} were rejected. " . ($reason !== '' ? "Reason: {$reason}" : 'Please upload valid documents.'),
            ],
            'self_drive_pickup_otp_generated' => [
                'Pickup OTP',
                $otp !== ''
                    ? "Your pickup OTP for booking {$bookingNo} is {$otp}. It is valid for 30 minutes. Do not share it before vehicle handover."
                    : "Pickup OTP has been generated for booking {$bookingNo}.",
            ],
            'self_drive_pickup_otp_verified' => [
                'Pickup OTP Verified',
                "Pickup OTP for booking {$bookingNo} was verified successfully. Complete the pickup inspection to start your trip.",
            ],
            'self_drive_trip_started' => [
                'Trip Started',
                "Your self drive trip for booking {$bookingNo} has started.",
            ],
            'self_drive_return_otp_generated' => [
                'Return OTP',
                $otp !== ''
                    ? "Your return OTP for booking {$bookingNo} is {$otp}. It is valid for 30 minutes."
                    : "Return OTP has been generated for booking {$bookingNo}.",
            ],
            'self_drive_return_otp_verified' => [
                'Return OTP Verified',
                "Return OTP for booking {$bookingNo} was verified. Please complete the return inspection.",
            ],
            'self_drive_final_bill_generated' => [
                'Final Bill Generated',
                "Final bill for booking {$bookingNo} has been generated. Final amount: ₹{$amount}.",
            ],
            'self_drive_refund_pending' => [
                'Refund Initiated',
                "A refund of ₹{$amount} is pending for booking {$bookingNo}.",
            ],
            'self_drive_refund_completed' => [
                'Refund Completed',
                "Your refund of ₹{$amount} for booking {$bookingNo} has been completed.",
            ],
            'self_drive_booking_cancelled' => [
                'Booking Cancelled',
                "Your self drive booking {$bookingNo} has been cancelled." . ($reason !== '' ? " Reason: {$reason}" : ''),
            ],
            default => [
                'Self Drive Booking Update',
                "There is an update for your self drive booking {$bookingNo}.",
            ],
        };
    }

    private function resolveDeviceToken(?User $customer): ?string
    {
        if (! $customer) {
            return null;
        }

        foreach (['device_token', 'fcm_token', 'firebase_token'] as $field) {
            $value = trim((string) ($customer->{$field} ?? ''));

            if ($value !== '') {
                return $value;
            }
        }

        return null;
    }

    private function normalizeMobile(mixed $mobile): string
    {
        $normalized = preg_replace('/\D+/', '', (string) $mobile) ?: '';

        if (strlen($normalized) === 12 && str_starts_with($normalized, '91')) {
            $normalized = substr($normalized, 2);
        }

        return $normalized;
    }

    private function nullableFloat(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : (float) $value;
    }

    private function money(mixed $value): float
    {
        return round(max(0, (float) $value), 2);
    }

    private function booleanValue(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), [
            '1',
            'true',
            'yes',
            'on',
            'included',
        ], true);
    }

    private function failure(
        string $message,
        int $code = 422,
        ?Throwable $exception = null
    ): array {
        if ($exception) {
            Log::error('SelfDriveBookingService failure.', [
                'message' => $message,
                'exception' => $exception->getMessage(),
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
            ]);
        }

        return [
            'status' => false,
            'message' => $message,
            'code' => $code,
            'errors' => $exception && config('app.debug')
                ? $exception->getMessage()
                : null,
        ];
    }
}