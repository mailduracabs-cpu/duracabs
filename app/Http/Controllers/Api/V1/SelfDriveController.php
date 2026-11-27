<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\SelfDriveBooking;
use App\Models\AppMedia;
use App\Enums\MediaType;
use App\Services\Media\MediaService;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\SelfDriveAvailabilityService;
use App\Services\SelfDriveBookingService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

class SelfDriveController extends BaseApiController
{
    public function __construct(
        private readonly SelfDriveBookingService $bookingService,
        private readonly SelfDriveAvailabilityService $availabilityService
    ) {
    }

    public function index(Request $request)
    {
        $query = Vehicle::query()
            ->with('transporter')
            ->availableForCustomer()
            ->selfDrive()->cars()
            ->whereNotNull('transporter_profile_id');

        foreach (['fuel_type', 'transmission'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, strtolower(trim((string) $request->$field)));
            }
        }

        if ($request->filled('category')) {
            $query->where('car_classification', 'like', '%' . trim((string) $request->category) . '%');
        }

        $vehicles = $query->latest('id')->get()
            ->map(fn (Vehicle $vehicle) => $this->vehicleData($vehicle))
            ->values();

        return $this->success($vehicles, 'Self drive vehicles loaded');
    }

    public function heroVehicles(Request $request)
    {
        $limit = max(1, min((int) $request->input('limit', 10), 20));

        $pickupLat = $request->filled('pickup_lat')
            ? (float) $request->input('pickup_lat')
            : null;

        $pickupLng = $request->filled('pickup_lng')
            ? (float) $request->input('pickup_lng')
            : null;

        $vehicles = Vehicle::query()
            ->with('transporter')
            ->availableForCustomer()
            ->selfDrive()->cars()
            ->whereNotNull('transporter_profile_id')
            ->latest('id')
            ->get()
            ->map(function (Vehicle $vehicle) use ($pickupLat, $pickupLng) {
                $distance = null;
                $transporter = $vehicle->transporter;

                if ($pickupLat !== null && $pickupLng !== null && $transporter) {
                    $vendorLat = $transporter->pickup_latitude
                        ?? $transporter->pickup_lat
                        ?? null;

                    $vendorLng = $transporter->pickup_longitude
                        ?? $transporter->pickup_lng
                        ?? null;

                    if ($vendorLat !== null && $vendorLng !== null) {
                        $distance = $this->distanceKm(
                            $pickupLat,
                            $pickupLng,
                            (float) $vendorLat,
                            (float) $vendorLng
                        );

                        $serviceRadius = (float) (
                            $transporter->service_radius_km ?? 40
                        );

                        if ($distance > $serviceRadius) {
                            return null;
                        }
                    }
                }

                $data = $this->vehicleData($vehicle, $distance);
                $dailyPrice = $this->dailyVehiclePrice($vehicle);

                return [
                    ...$data,
                    'title' => $data['vehicle_name'],
                    'subtitle' => 'Self Drive Car',
                    'image_url' => $this->publicImageUrl(
                        $vehicle->front_image
                            ?? $vehicle->image
                            ?? null
                    ),
                    'daily_price' => $dailyPrice,
                    'price_24_hours' => $dailyPrice,
                    'banner_type' => 'vehicle',
                    'vehicle_id' => $vehicle->id,
                ];
            })
            ->filter()
            ->take($limit)
            ->values();

        return $this->success(
            $vehicles,
            'Self drive hero vehicles loaded'
        );
    }

    public function search(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_lat' => 'required|numeric|between:-90,90',
            'pickup_lng' => 'required|numeric|between:-180,180',
            'pickup_location' => 'required|string|max:500',
            'start_date' => 'required_without:start_datetime|date',
            'start_time' => 'required_without:start_datetime',
            'end_date' => 'required_without:end_datetime|date',
            'end_time' => 'required_without:end_datetime',
            'start_datetime' => 'nullable|date',
            'end_datetime' => 'nullable|date|after:start_datetime',
            'fuel_type' => 'nullable|string|max:50',
            'transmission' => 'nullable|string|max:50',
            'category' => 'nullable|string|max:100',
            'seats' => 'nullable|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $result = $this->availabilityService->search(
            $validator->validated()
        );

        if (! ($result['status'] ?? false)) {
            return $this->serviceResponse($result);
        }

        // A shared availability service can contain multiple rental types.
        // Enforce the car endpoint's type using persisted vehicle records, never client labels.
        $vehicles = collect(data_get($result, 'data.vehicles', []));
        $ids = $vehicles->map(fn ($row) => (int) data_get($row, 'id', data_get($row, 'vehicle_id', 0)))->filter()->all();
        $carIds = Vehicle::query()->availableForCustomer()->selfDrive()->cars()
            ->whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $vehicles = $vehicles->filter(fn ($row) => in_array((int) data_get($row, 'id', data_get($row, 'vehicle_id', 0)), $carIds, true))
            ->map(fn ($row) => array_merge($row instanceof \Illuminate\Contracts\Support\Arrayable ? $row->toArray() : (array) $row, ['vehicle_type' => 'car', 'service_type' => 'self_drive']))->values();
        return $this->success($vehicles, (string) ($result['message'] ?? 'Available cars loaded'));
    }

    public function show($id)
    {
        $vehicle = Vehicle::query()
            ->with('transporter')
            ->availableForCustomer()
            ->selfDrive()->cars()
            ->find($id);

        if (! $vehicle) {
            return $this->error('Self drive vehicle not found', 404);
        }

        return $this->success($this->vehicleData($vehicle), 'Self drive vehicle loaded');
    }

    public function checkAvailability(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_id' => 'required|integer|exists:vehicles,id',
            'pickup_lat' => 'nullable|numeric|between:-90,90',
            'pickup_lng' => 'nullable|numeric|between:-180,180',
            'pickup_latitude' => 'nullable|numeric|between:-90,90',
            'pickup_longitude' => 'nullable|numeric|between:-180,180',
            'start_date' => 'required_without:start_datetime|date',
            'start_time' => 'required_without:start_datetime',
            'end_date' => 'required_without:end_datetime|date',
            'end_time' => 'required_without:end_datetime',
            'start_datetime' => 'nullable|date',
            'end_datetime' => 'nullable|date|after:start_datetime',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->serviceResponse(
            $this->availabilityService->check($validator->validated())
        );
    }

    public function customerProfile(Request $request)
    {
        $customer = $request->user();

        if (! ($customer instanceof User)) {
            return $this->error('Customer not found. Please login again.', 401);
        }

        $data = $customer->customerProfileData();
        $documents = [];
        foreach (['aadhaar_front', 'aadhaar_back', 'driving_licence_front', 'driving_licence_back'] as $type) {
            $available = filled($this->documentPath($type, $customer, null));
            $documents[$type] = [
                'available' => $available,
                'url' => $available ? url('api/v1/self-drive/customer-document/' . $type) : null,
            ];
        }
        $data['customer_documents'] = $documents;
        $data['aadhaar_number'] = $customer->aadhar_number ?? $customer->aadhaar_number;
        $data['driving_licence_number'] = $customer->driving_licence_number;
        $data['kyc_status'] = $customer->kyc_status;
        $data['kyc_approved'] = $customer->isKycApproved();
        $data['kyc_complete'] = $customer->hasCompleteKyc();

        return $this->success($data, 'Customer profile loaded');
    }

    public function updateCustomerProfile(Request $request)
    {
        $customer = $this->customerFromRequest($request);

        if (! $customer) {
            return $this->error('Customer not found. Please login again.', 401);
        }

        $validator = Validator::make($request->all(), [
            'name' => 'nullable|string|max:120',
            'email' => 'nullable|email|max:190',
            'mobile' => 'nullable|string|max:20',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $data = array_filter([
            'name' => $request->name,
            'email' => $request->email,
            'mobile' => $request->mobile,
        ], fn ($value) => $value !== null);

        if ($data) {
            $customer->update($data);
        }

        return $this->success($customer->fresh()->customerProfileData(), 'Customer profile updated');
    }

    public function booking(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_id' => 'required|integer|exists:vehicles,id',
            'customer_id' => 'nullable|integer|exists:users,id',
            'customer_name' => 'nullable|string|max:120',
            'customer_mobile' => 'nullable|string|max:20',
            'customer_email' => 'nullable|email|max:190',
            'mobile' => 'nullable|string|max:20',
            'email' => 'nullable|email|max:190',
            'pickup_location' => 'required|string|max:500',
            'pickup_latitude' => 'nullable|numeric|between:-90,90',
            'pickup_longitude' => 'nullable|numeric|between:-180,180',
            'start_date' => 'required_without:start_datetime|date',
            'start_time' => 'required_without:start_datetime',
            'end_date' => 'required_without:end_datetime|date',
            'end_time' => 'required_without:end_datetime',
            'start_datetime' => 'nullable|date',
            'end_datetime' => 'nullable|date|after:start_datetime',
            'payment_type' => 'required|in:advance,full',
            'paid_amount' => 'nullable|numeric|min:0',
            'payment_method' => 'nullable|string|max:50',
            'payment_reference' => 'nullable|string|max:255',
            'free_km' => 'nullable|numeric|min:0',
            'extra_hour_rate' => 'nullable|numeric|min:0',
            'extra_km_rate' => 'nullable|numeric|min:0',
            'unlimited_kms' => 'nullable|boolean',
            'unlimited_km_selected' => 'nullable|boolean',
            'special_request_total' => 'nullable|numeric|min:0',
            'extra_service_amount' => 'nullable|numeric|min:0',
            'toll_amount' => 'nullable|numeric|min:0',
            'parking_amount' => 'nullable|numeric|min:0',
            'government_tax_amount' => 'nullable|numeric|min:0',
            'permit_tax_amount' => 'nullable|numeric|min:0',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $user = $request->user();
        if (! ($user instanceof User)) {
            return $this->error('Unauthenticated.', 401);
        }

        return $this->serviceResponse(
            $this->bookingService->create(
                $request->all(),
                $user instanceof User ? $user : null
            )
        );
    }

    public function pendingBooking(Request $request)
    {
        $user = $request->user();
        if (! ($user instanceof User)) {
            return $this->error('Unauthenticated.', 401);
        }

        return $this->serviceResponse(
            $this->bookingService->pendingBooking(
                $request->all(),
                $user instanceof User ? $user : null
            )
        );
    }

    public function bookingStatus(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $user = $request->user();
        if (! ($user instanceof User)) {
            return $this->error('Unauthenticated.', 401);
        }

        $result = $this->bookingService->details($request->booking_id, $user);

        return $this->serviceResponse(
            $this->withBookingDocuments($result, $request->booking_id, $user)
        );
    }

    public function bookingDetails(Request $request, $bookingId)
    {
        $user = $request->user();
        if (! ($user instanceof User)) {
            return $this->error('Unauthenticated.', 401);
        }

        $result = $this->bookingService->details($bookingId, $user);

        return $this->serviceResponse(
            $this->withBookingDocuments($result, $bookingId, $user)
        );
    }

    public function vendorConfirm(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->serviceResponse(
            $this->bookingService->vendorConfirm($request->booking_id)
        );
    }

    public function vendorReject(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required',
            'reason' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        return $this->serviceResponse(
            $this->bookingService->vendorReject(
                $request->booking_id,
                $request->reason
            )
        );
    }

    public function uploadAadhaar(Request $request)
    {
        return $this->uploadCustomerDocument(
            $request,
            'aadhaar',
            'aadhar_number',
            'aadhar_front',
            'aadhar_back'
        );
    }

    public function uploadDrivingLicence(Request $request)
    {
        return $this->uploadCustomerDocument(
            $request,
            'driving_licence',
            'driving_licence_number',
            'driving_licence_front',
            'driving_licence_back'
        );
    }

    public function verifyDocuments(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required|integer',
            'approved' => 'required|boolean',
            'reason' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $booking = $this->bookingRow($request->booking_id);

        if (! $booking) {
            return $this->error('Booking not found', 404);
        }

        $customer = User::find($booking->customer_id);

        if (! $customer || ! $customer->hasCompleteKyc()) {
            return $this->error('Customer Aadhaar and Driving Licence are incomplete', 422);
        }

        $approved = $request->boolean('approved');
        $customer->update([
            'kyc_status' => $approved
                ? User::KYC_VENDOR_APPROVED
                : User::KYC_VENDOR_REJECTED,
        ]);

        $response = $this->updateBooking($request, $approved ? [
            'document_status' => 'approved',
            'documents_verified_at' => now(),
            'booking_confirmed_at' => now(),
            'booking_status' => 'confirmed',
            'status' => 'confirmed',
        ] : [
            'document_status' => 'rejected',
            'documents_rejected_at' => now(),
            'document_rejection_reason' => $request->reason,
            'booking_status' => 'documents_rejected',
        ], $approved ? 'Documents approved' : 'Documents rejected');

        $this->bookingService->notifyLifecycleEvent(
            $booking->id,
            $approved ? 'self_drive_kyc_approved' : 'self_drive_kyc_rejected',
            ['reason' => $request->reason]
        );

        return $response;
    }

    public function generatePickupOtp(Request $request)
    {
        $booking = $this->bookingRow($request->booking_id);

        if (! $booking || $booking->document_status !== 'approved') {
            return $this->error('Approved documents are required', 422);
        }

        $otp = (string) random_int(1000, 9999);

        DB::table('self_drive_bookings')->where('id', $booking->id)->update([
            'pickup_otp' => $otp,
            'pickup_otp_generated_at' => now(),
            'pickup_otp_expires_at' => now()->addMinutes(30),
            'pickup_otp_attempts' => 0,
            'booking_status' => 'pickup_otp_generated',
            'updated_at' => now(),
        ]);

        $this->bookingService->notifyLifecycleEvent(
            $booking->id,
            'self_drive_pickup_otp_generated',
            ['otp' => $otp]
        );

        return $this->success([
            'booking_id' => $booking->id,
            'pickup_otp' => $otp,
            'expires_in_minutes' => 30,
        ], 'Pickup OTP generated');
    }

    public function verifyPickupOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required',
            'otp' => 'required|digits:4',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $booking = $this->bookingRow($request->booking_id);

        if (! $booking) {
            return $this->error('Booking not found', 404);
        }

        if (
            $booking->vendor_confirmation_status !== 'confirmed' ||
            $booking->document_status !== 'approved'
        ) {
            return $this->error(
                'Vendor confirmation and approved documents are required',
                422
            );
        }

        if (
            (string) $booking->pickup_otp !== (string) $request->otp ||
            ! $booking->pickup_otp_expires_at ||
            Carbon::parse($booking->pickup_otp_expires_at)->isPast()
        ) {
            DB::table('self_drive_bookings')
                ->where('id', $booking->id)
                ->increment('pickup_otp_attempts');

            return $this->error('Invalid or expired pickup OTP', 422);
        }

        DB::table('self_drive_bookings')
            ->where('id', $booking->id)
            ->update([
                'pickup_otp_verified_at' => now(),
                'registration_unlocked_at' => now(),
                'booking_status' => 'pickup_inspection_required',
                'status' => 'confirmed',
                'updated_at' => now(),
            ]);

        $this->bookingService->notifyLifecycleEvent(
            $booking->id,
            'self_drive_pickup_otp_verified'
        );

        return $this->success([
            ...$this->unlockedVehicleData($booking->vehicle_id),
            'booking_id' => $booking->id,
            'booking_status' => 'pickup_inspection_required',
            'next_required_step' => 'pickup_photos_and_start_km',
        ], 'Pickup OTP verified. Upload pickup photos and Start KM to start trip.');
    }

    public function generateEndOtp(Request $request)
    {
        $booking = $this->bookingRow($request->booking_id);

        if (! $booking || ! $booking->canReturn()) {
            return $this->error('Running booking not found', 422);
        }

        $otp = (string) random_int(1000, 9999);

        DB::table('self_drive_bookings')->where('id', $booking->id)->update([
            'return_otp' => $otp,
            'return_otp_generated_at' => now(),
            'return_otp_expires_at' => now()->addMinutes(30),
            'return_otp_attempts' => 0,
            'end_requested_at' => now(),
            'booking_status' => 'end_otp_generated',
            'updated_at' => now(),
        ]);

        $this->bookingService->notifyLifecycleEvent(
            $booking->id,
            'self_drive_return_otp_generated',
            ['otp' => $otp]
        );

        return $this->success([
            'booking_id' => $booking->id,
            'end_otp' => $otp,
            'expires_in_minutes' => 30,
        ], 'End OTP generated');
    }

    public function verifyEndOtp(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required|integer',
            'otp' => 'required|digits:4',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $booking = $this->bookingRow($request->booking_id);

        if (
            ! $booking ||
            $booking->return_otp !== $request->otp ||
            ! $booking->return_otp_expires_at ||
            Carbon::parse($booking->return_otp_expires_at)->isPast()
        ) {
            return $this->error('Invalid or expired end OTP', 422);
        }

        DB::table('self_drive_bookings')->where('id', $booking->id)->update([
            'return_otp_verified_at' => now(),
            'trip_end_datetime' => now(),
            'booking_status' => 'inspection_pending',
            'updated_at' => now(),
        ]);

        $this->bookingService->notifyLifecycleEvent(
            $booking->id,
            'self_drive_return_otp_verified'
        );

        return $this->success([
            'booking_id' => $booking->id,
            'booking_status' => 'inspection_pending',
        ], 'End OTP verified');
    }


    /**
     * Receive the customer's latest live location for a running Self Drive trip.
     */
    public function updateCustomerLiveLocation(Request $request, $bookingId)
    {
        $validator = Validator::make($request->all(), [
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'sharing_enabled' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $customer = $this->customerFromRequest($request);

        if (! $customer) {
            return $this->error('Please login again', 401);
        }

        $booking = $this->bookingRow($bookingId);

        if (! $booking) {
            return $this->error('Self drive booking not found', 404);
        }

        if ((int) $booking->customer_id !== (int) $customer->id) {
            return $this->error('You are not allowed to update this booking location', 403);
        }

        if (! $booking->isRunning()) {
            return $this->error('Live location can only be shared during a running trip', 422);
        }

        $booking->forceFill([
            'customer_live_lat' => (float) $request->input('latitude'),
            'customer_live_lng' => (float) $request->input('longitude'),
            'location_sharing_enabled' => $request->boolean('sharing_enabled', true),
            'customer_live_location_updated_at' => now(),
        ])->saveQuietly();

        return $this->success([
            'booking_id' => $booking->id,
            'booking_no' => $booking->booking_no,
            'customer_live_lat' => (float) $booking->customer_live_lat,
            'customer_live_lng' => (float) $booking->customer_live_lng,
            'location_sharing_enabled' => (bool) $booking->location_sharing_enabled,
            'customer_live_location_updated_at' =>
                $booking->customer_live_location_updated_at?->toIso8601String(),
        ], 'Customer live location updated');
    }

    /**
     * Stop customer live-location sharing for this Self Drive booking.
     */
    public function stopCustomerLiveLocation(Request $request, $bookingId)
    {
        $customer = $this->customerFromRequest($request);

        if (! $customer) {
            return $this->error('Please login again', 401);
        }

        $booking = $this->bookingRow($bookingId);

        if (! $booking) {
            return $this->error('Self drive booking not found', 404);
        }

        if ((int) $booking->customer_id !== (int) $customer->id) {
            return $this->error('You are not allowed to update this booking location', 403);
        }

        $booking->forceFill([
            'location_sharing_enabled' => false,
            'customer_live_location_updated_at' => now(),
        ])->saveQuietly();

        return $this->success([
            'booking_id' => $booking->id,
            'booking_no' => $booking->booking_no,
            'location_sharing_enabled' => false,
            'customer_live_location_updated_at' =>
                $booking->customer_live_location_updated_at?->toIso8601String(),
        ], 'Customer live location sharing stopped');
    }

    /**
     * Stream a document only to the authenticated owner of this booking.
     * Vehicle files retain the pickup OTP/registration unlock requirement.
     */
    private const PROFILE_DOCUMENT_SLOTS = [
        'aadhaar_front' => 'masked_aadhaar',
        'aadhaar_back' => 'aadhaar_back',
        'driving_licence_front' => 'licence_front',
        'driving_licence_back' => 'licence_back',
    ];

    public function vehicleDocument(Request $request, $bookingId, string $type)
    {
        $customer = $request->user();

        if (! ($customer instanceof User)) {
            return $this->error('Please login again', 401);
        }

        $booking = $this->bookingRow($bookingId);

        if (! $booking) {
            return $this->error('Self drive booking not found', 404);
        }

        if ((int) $booking->customer_id !== (int) $customer->id) {
            return $this->error('You are not allowed to view this booking document', 403);
        }

        $type = strtolower(trim($type));
        $vehicleTypes = ['rc', 'insurance', 'puc', 'pollution'];
        $identityTypes = ['aadhaar_front', 'aadhaar_back', 'driving_licence_front', 'driving_licence_back'];

        if (! in_array($type, [...$vehicleTypes, ...$identityTypes], true)) {
            return $this->error('Document type not supported', 404);
        }

        $isVehicle = in_array($type, $vehicleTypes, true);
        if ($isVehicle && ! $this->vehicleDocumentsUnlocked($booking)) {
            return $this->error('Vehicle documents are locked until pickup OTP verification', 403);
        }

        $vehicle = $isVehicle ? Vehicle::find($booking->vehicle_id) : null;
        if ($isVehicle && ! $vehicle) {
            return $this->error('Vehicle not found', 404);
        }

        if (! $isVehicle && $request->query('source') !== 'trip') {
            $slot = self::PROFILE_DOCUMENT_SLOTS[$type] ?? null;
            if ($slot !== null && isset(CustomerKycController::manualPhotos($customer)[$slot])) {
                return CustomerKycController::manualPhotoResponse($customer, $slot);
            }
        }

        $path = $this->documentPath($type, $customer, $vehicle);
        if (blank($path)) {
            return $this->error('Document not available', 404);
        }

        return $this->streamBookingDocument($path, $booking->id, $type, $this->documentMedia($type, $customer, $vehicle)['disk'] ?? null);
    }

    /** Profile KYC files do not require an active booking. */
    public function customerDocument(Request $request, string $type)
    {
        $customer = $request->user();
        if (! ($customer instanceof User)) {
            return $this->error('Please login again', 401);
        }
        if (! in_array($type, ['aadhaar_front', 'aadhaar_back', 'driving_licence_front', 'driving_licence_back'], true)) {
            return $this->error('Document type not supported', 404);
        }
        // Identity is taken from the token, never a submitted customer ID/mobile.
        $path = $this->documentPath($type, $customer, null);
        if (blank($path)) {
            return $this->error('Document not uploaded', 404);
        }
        return $this->streamBookingDocument($path, null, $type, $this->documentMedia($type, $customer, null)['disk'] ?? null);
    }

    private function vehicleDocumentsUnlocked(object $booking): bool
    {
        return $booking instanceof \App\Models\SelfDriveBooking
            && \App\Services\CustomerSelfDriveHandover::documentsUnlocked($booking);
    }

    private function documentPath(string $type, ?User $customer, ?Vehicle $vehicle): ?string
    {
        $media = $this->documentMedia($type, $customer, $vehicle);
        if ($media !== null) {
            return $media['path'];
        }
        $columns = match ($type) {
            'rc' => ['rc_image', 'registration_certificate_image'],
            'insurance' => ['insurance_image', 'insurance_document'],
            'puc', 'pollution' => ['polution_image', 'pollution_image', 'puc_image'],
            'aadhaar_front' => ['aadhar_front', 'aadhaar_front', 'aadhaar_front_image'],
            'aadhaar_back' => ['aadhar_back', 'aadhaar_back', 'aadhaar_back_image'],
            'driving_licence_front' => ['driving_licence_front', 'driving_license_front'],
            'driving_licence_back' => ['driving_licence_back', 'driving_license_back'],
            default => [],
        };
        $model = in_array($type, ['rc', 'insurance', 'puc', 'pollution'], true) ? $vehicle : $customer;
        if (! $model) {
            return null;
        }
        foreach ($columns as $column) {
            $value = $model->getAttribute($column);
            if (is_string($value) && in_array(substr(ltrim($value), 0, 1), ['[', '{'], true)) {
                $decoded = json_decode($value, true);
                if (is_array($decoded)) {
                    $value = $decoded;
                }
            }
            if (is_array($value)) {
                $value = $value['path'] ?? $value['file'] ?? $value['url'] ?? reset($value);
            }
            if (is_string($value) && filled(trim($value))) {
                return trim($value);
            }
        }
        return null;
    }

    /** Read media storage keys, not public URLs, so private documents stay private. */
    private function documentMedia(string $type, ?User $customer, ?Vehicle $vehicle): ?array
    {
        $column = match ($type) {
            'rc' => 'rc_media_id',
            'insurance' => 'insurance_media_id',
            'puc', 'pollution' => 'pollution_media_id',
            default => null,
        };
        if ($column === null || $vehicle === null || ! $vehicle->getAttribute($column)) {
            return null;
        }
        $media = AppMedia::query()->find($vehicle->getAttribute($column));
        $path = $media?->getAttribute('original_path');
        if (! is_string($path) || trim($path) === '') {
            return null;
        }
        return ['path' => trim($path), 'disk' => $media->getAttribute('disk') ?: config('filesystems.default')];
    }

    private function bookingDocumentUrl(object $booking, string $type): string
    {
        return url('api/v1/self-drive/booking/' . rawurlencode((string) $booking->id) . '/document/' . $type);
    }

    private function withBookingDocuments(array $result, $bookingId, User $customer): array
    {
        if (! ($result['status'] ?? false)) {
            return $result;
        }
        $booking = $this->bookingRow($bookingId);
        if (! $booking) {
            return ['status' => false, 'message' => 'Self drive booking not found', 'code' => 404];
        }
        if ((int) $booking->customer_id !== (int) $customer->id) {
            return ['status' => false, 'message' => 'You are not allowed to view this booking', 'code' => 403];
        }
        $data = $result['data'] ?? [];
        if ($data instanceof \Illuminate\Contracts\Support\Arrayable) {
            $data = $data->toArray();
        }
        if (! is_array($data)) {
            // Preserve an unexpected service contract instead of silently replacing it.
            return $result;
        }
        // Admin Rental Total includes GST; total_amount is the original/base rate.
        // Reading the booking must never recalculate or mutate payment records.
        $rent = $booking->effectiveRentalAmount();
        $deposit = round((float) ($booking->security_deposit ?? 0), 2);
        $data['final_amount'] = $rent;
        $data['estimated_amount'] = $rent;
        $data['estimated_rent'] = $rent;
        $data['security_deposit'] = $deposit;
        $data['full_booking_amount'] = round($rent + $deposit, 2);
        $data['grand_total'] = $data['full_booking_amount'];
        $data['paid_amount'] = (float) ($booking->paid_amount ?? 0);
        $data['remaining_amount'] = (float) ($booking->remaining_amount ?? 0);
        $data['updated_at'] = $booking->updated_at?->toIso8601String();
        foreach (['invoice', 'agreement'] as $type) {
            $available = Route::has('self-drive.customer-rental-document');
            $data[$type . '_available'] = $available;
            $data[$type . '_url'] = $available
                ? URL::temporarySignedRoute('self-drive.customer-rental-document', now()->addMinutes(10), [
                    'bookingId' => $booking->id,
                    'type' => $type,
                ])
                : null;
        }
        // Keep booking-specific contact details when supplied by the service.
        // Fall back to the verified booking owner's profile for older records.
        $contact = $data['customer'] ?? [];
        if ($contact instanceof \Illuminate\Contracts\Support\Arrayable) {
            $contact = $contact->toArray();
        }
        $contact = is_array($contact) ? $contact : [];
        $firstContactValue = static function (...$values): ?string {
            foreach ($values as $value) {
                if (! is_scalar($value)) {
                    continue;
                }
                $text = trim((string) $value);
                if ($text !== '' && ! in_array(strtolower($text), ['--', 'null', 'undefined'], true)) {
                    return $text;
                }
            }
            return null;
        };
        $contact['name'] = $firstContactValue(
            $contact['name'] ?? null, $contact['customer_name'] ?? null,
            $data['customer_name'] ?? null, $booking->customer_name, $customer->name
        );
        $contact['mobile'] = $firstContactValue(
            $contact['mobile'] ?? null, $contact['customer_mobile'] ?? null, $contact['phone'] ?? null,
            $data['customer_mobile'] ?? null, $booking->customer_mobile, $customer->mobile, $customer->phone
        );
        $contact['email'] = $firstContactValue(
            $contact['email'] ?? null, $contact['customer_email'] ?? null,
            $data['customer_email'] ?? null, $booking->customer_email, $customer->email
        );
        $data['customer'] = $contact;
        $data['customer_name'] = $contact['name'];
        $data['customer_mobile'] = $contact['mobile'];
        $data['customer_email'] = $contact['email'];
        $vehicle = Vehicle::find($booking->vehicle_id);
        $unlocked = $this->vehicleDocumentsUnlocked($booking);
        $identity = [];
        $profilePhotos = CustomerKycController::manualPhotos($customer);
        foreach (['aadhaar_front', 'aadhaar_back', 'driving_licence_front', 'driving_licence_back'] as $type) {
            $profileSlot = self::PROFILE_DOCUMENT_SLOTS[$type] ?? null;
            $fromProfile = $profileSlot !== null && isset($profilePhotos[$profileSlot]);
            $tripAvailable = filled($this->documentPath($type, $customer, $vehicle));
            $available = $fromProfile || $tripAvailable;
            $identity[$type] = [
                'available' => $available,
                'source' => $fromProfile ? 'profile_kyc' : 'trip',
                'url' => $available ? $this->bookingDocumentUrl($booking, $type) : null,
            ];
        }
        $vehicleDocuments = [];
        foreach (['rc', 'insurance', 'puc'] as $type) {
            $available = filled($this->documentPath($type, $customer, $vehicle));
            $vehicleDocuments[$type] = [
                'available' => $available,
                'locked' => ! $unlocked,
                'url' => $available && $unlocked ? $this->bookingDocumentUrl($booking, $type) : null,
            ];
            if ($fromProfile && $tripAvailable) {
                $identity['trip_'.$type] = [
                    'available' => true,
                    'source' => 'trip',
                    'url' => $this->bookingDocumentUrl($booking, $type).'?source=trip',
                ];
            }
        }
        // Match the existing SelfDriveBookingChatController authorization.
        // Never expose chat/call for an ineligible booking.
        $canContactVendor = \App\Services\CustomerSelfDriveHandover::canChat(
            $booking,
            $customer
        ) && (int) ($booking->transporter?->user_id ?? 0) > 0
          && (int) $booking->transporter->user_id !== (int) $customer->id;

        $data['chat_available'] = $canContactVendor;
        $data['call_available'] = $canContactVendor
            && \App\Services\SelfDriveVoiceCall::configured();

        $data['customer_documents'] = $identity;
        $data['vehicle_documents'] = $vehicleDocuments;
        $data['aadhaar_number'] = $customer->aadhar_number ?? $customer->aadhaar_number;
        $data['driving_licence_number'] = $customer->driving_licence_number;
        $data['registration_unlocked'] = $unlocked;
        $data['vehicle_number'] = $unlocked ? $vehicle?->vehicle_number : null;
        // Maintain the old vehicle-document keys without exposing storage paths.
        $data['documents'] = $unlocked ? [
            'rc_image' => $vehicleDocuments['rc']['url'],
            'insurance_image' => $vehicleDocuments['insurance']['url'],
            'pollution_image' => $vehicleDocuments['puc']['url'],
        ] : null;
        $result['data'] = $data;
        return $result;
    }

    private function streamBookingDocument(string $path, $bookingId, string $type, ?string $preferredDisk = null)
    {
        $path = trim(str_replace('\\', '/', $path));
        $isUrl = filter_var($path, FILTER_VALIDATE_URL) !== false;
        if ($isUrl) {
            $scheme = strtolower((string) parse_url($path, PHP_URL_SCHEME));
            if (! in_array($scheme, ['http', 'https'], true)) {
                return $this->error('Document URL not supported', 404);
            }
            // Resolve same-site legacy storage URLs through disks first. A stored
            // external CDN/S3 URL is redirected only after booking ownership checks.
            $sameHost = strcasecmp((string) parse_url($path, PHP_URL_HOST), (string) parse_url(url('/'), PHP_URL_HOST)) === 0;
            if (! $sameHost) {
                return redirect()->away($path)->header('Cache-Control', 'private, no-store');
            }
            $path = rawurldecode((string) parse_url($path, PHP_URL_PATH));
        }

        $normalized = ltrim($path, '/');
        $normalized = preg_replace('#^(?:public/)?storage/(?:app/public/)?#', '', $normalized) ?: $normalized;
        $candidates = array_unique([
            $normalized,
            preg_replace('#^(?:storage/app/)?public/#', '', $normalized) ?: $normalized,
            preg_replace('#^storage/app/#', '', $normalized) ?: $normalized,
            preg_replace('#^(?:storage/app/)?private/#', '', $normalized) ?: $normalized,
        ]);
        $diskNames = $preferredDisk !== null
            ? [$preferredDisk]
            : array_unique(array_filter(['public', 'local', config('filesystems.default')]));
        foreach ($diskNames as $diskName) {
            try {
                $disk = Storage::disk($diskName);
                foreach ($candidates as $candidate) {
                    if (str_contains($candidate, '../') || ! $disk->exists($candidate)) {
                        continue;
                    }
                    return $disk->response($candidate, basename($candidate), [
                        'Cache-Control' => 'private, no-store',
                        'X-Content-Type-Options' => 'nosniff',
                    ], 'inline');
                }
            } catch (\Throwable $e) {
                Log::warning('Self drive booking document read failed', [
                    'booking_id' => $bookingId, 'document_type' => $type,
                    'disk' => $diskName, 'error' => $e->getMessage(),
                ]);
            }
        }
        // Retain support for legacy absolute paths, limited to application storage.
        $resolved = realpath($path);
        $storageRoot = realpath(storage_path('app'));
        if ($resolved && $storageRoot && str_starts_with($resolved, $storageRoot . DIRECTORY_SEPARATOR)
            && is_file($resolved) && is_readable($resolved)) {
            return response()->file($resolved, [
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }
        return $this->error('Document file not found', 404);
    }

    public function pickupUpload(Request $request)
    {
        
        $rules = [
            'booking_id' => 'required',
            'pickup_km' => 'nullable|numeric|min:0',
            'photos' => 'required|array',
        ];

        foreach (\App\Services\CustomerSelfDriveHandover::PHOTOS as $slot) {
            $rules['photos.'.$slot] = 'required|image|mimes:jpg,jpeg,png,webp|max:25600';
        }

        $request->validate($rules);

        $customer = $request->user();
        abort_unless($customer, 401);

        $booking = $this->bookingRow($request->booking_id);
        abort_unless($booking, 404);
        abort_unless((int) $booking->customer_id === (int) $customer->id, 403);

        $result = DB::transaction(function () use ($booking, $request, $customer) {

            $booking = SelfDriveBooking::query()
                ->lockForUpdate()
                ->findOrFail($booking->id);

            abort_unless((int) $booking->customer_id === (int) $customer->id, 403);

            if ($booking->isRunning()) {
                return ['booking_id' => $booking->id, 'booking_status' => 'running', 'trip_started' => true];
            }

            abort_unless(
                \App\Services\CustomerSelfDriveHandover::canPickup($booking, $customer),
                422,
                'Booking is not eligible for pickup yet.'
            );

            $images = [];
            $mediaService = app(MediaService::class);

            foreach (\App\Services\CustomerSelfDriveHandover::PHOTOS as $slot) {
                $media = $mediaService->uploadAndAttach(
                    file: $request->file('photos.'.$slot),
                    type: MediaType::Other,
                    usable: $booking,
                    fieldName: 'pickup_images',
                    module: 'self-drive-pickup',
                    options: [
                        'disk' => 'public',
                        'is_public' => true,
                        'deduplicate' => false,
                        'usage_metadata' => [
                            'booking_id' => $booking->id,
                            'inspection_type' => 'pickup',
                            'slot' => $slot,
                        ],
                    ],
                );

                $images[] = $media->storedPath();
            }

            DB::table('self_drive_bookings')
                ->where('id', $booking->id)
                ->update([
                    'pickup_images' => json_encode($images),
                    'start_km' => $request->pickup_km,
                    'trip_start_datetime' => now(),
                    'booking_status' => 'running',
                    'status' => 'running',
                    'updated_at' => now(),
                ]);

            return [
                'booking_id' => $booking->id,
                'booking_status' => 'running',
                'status' => 'running',
                'trip_started' => true,
                'pickup_images_uploaded' => true,
                'images' => $images,
            ];
        });

        return $this->success($result, 'Pickup photos uploaded successfully. Trip started.');

    }

    public function dropUpload(Request $request)
    {
        return $this->inspectionUpload($request, false);
    }

    public function finalBill($bookingId)
    {
        $booking = $this->bookingRow($bookingId);

        if (! $booking) {
            return $this->error('Booking not found', 404);
        }

        $tripStart = Carbon::parse($booking->trip_start_datetime ?: $booking->start_datetime);
        $tripEnd = Carbon::parse($booking->trip_end_datetime ?: now());
        $actualHours = max(1, (int) ceil($tripStart->diffInMinutes($tripEnd) / 60));
        $extraHours = max(0, $actualHours - $booking->booked_hours);
        $extraHourRate = (float) ($booking->extra_hour_rate ?: $booking->hourly_price);
        $extraHourAmount = $extraHours * $extraHourRate;
        $actualKm = max(0, (float) $booking->end_km - (float) $booking->start_km);
        $extraKm = max(0, $actualKm - (float) $booking->free_km);
        $extraKmAmount = $extraKm * (float) $booking->extra_km_rate;
        $charges = $extraHourAmount + $extraKmAmount +
            (float) $booking->damage_amount + (float) $booking->fuel_charge +
            (float) $booking->cleaning_charge + (float) $booking->late_return_charge +
            (float) $booking->other_charge;
        $finalAmount = (float) $booking->total_amount + $charges;
        $paidAmount = (float) $booking->paid_amount;
        $refund = max(0, $paidAmount - $finalAmount);
        $balance = max(0, $finalAmount - $paidAmount);

        DB::table('self_drive_bookings')->where('id', $booking->id)->update([
            'actual_hours' => $actualHours,
            'actual_km' => $actualKm,
            'extra_hours' => $extraHours,
            'extra_km' => $extraKm,
            'extra_hour_amount' => $extraHourAmount,
            'extra_km_amount' => $extraKmAmount,
            'final_amount' => $finalAmount,
            'refund_amount' => $refund,
            'balance_due' => $balance,
            'refund_status' => $refund > 0 ? 'pending' : 'not_applicable',
            'settlement_status' => $balance > 0 ? 'balance_due' : ($refund > 0 ? 'refund_pending' : 'settled'),
            'booking_status' => 'final_bill_generated',
            'final_bill_generated_at' => now(),
            'updated_at' => now(),
        ]);

        $this->bookingService->notifyLifecycleEvent(
            $booking->id,
            'self_drive_final_bill_generated',
            [
                'amount' => round($finalAmount, 2),
                'balance_due' => round($balance, 2),
                'refund_amount' => round($refund, 2),
            ]
        );

        if ($refund > 0) {
            $this->bookingService->notifyLifecycleEvent(
                $booking->id,
                'self_drive_refund_pending',
                ['amount' => round($refund, 2)]
            );
        }

        return $this->success([
            'booking_id' => $booking->id,
            'booking_no' => $booking->booking_no,
            'base_rent' => (float) $booking->total_amount,
            'actual_hours' => $actualHours,
            'extra_hours' => $extraHours,
            'extra_hour_amount' => round($extraHourAmount, 2),
            'actual_km' => round($actualKm, 2),
            'extra_km' => round($extraKm, 2),
            'extra_km_amount' => round($extraKmAmount, 2),
            'damage_amount' => (float) $booking->damage_amount,
            'fuel_charge' => (float) $booking->fuel_charge,
            'cleaning_charge' => (float) $booking->cleaning_charge,
            'other_charge' => (float) $booking->other_charge,
            'final_amount' => round($finalAmount, 2),
            'paid_amount' => round($paidAmount, 2),
            'refund_amount' => round($refund, 2),
            'balance_due' => round($balance, 2),
        ], 'Final bill generated');
    }

    public function refundStatus($bookingId)
    {
        $booking = $this->bookingRow($bookingId);

        if (! $booking) {
            return $this->error('Booking not found', 404);
        }

        return $this->success([
            'booking_id' => $booking->id,
            'refund_amount' => (float) $booking->refund_amount,
            'refund_status' => $booking->refund_status,
            'refund_reference' => $booking->refund_reference,
            'settlement_status' => $booking->settlement_status,
            'balance_due' => (float) $booking->balance_due,
        ], 'Refund status loaded');
    }

    public function kmCalculate(Request $request)
    {
        $request->validate([
            'pickup_km' => 'required|numeric|min:0',
            'drop_km' => 'required|numeric|gte:pickup_km',
            'free_km' => 'nullable|numeric|min:0',
            'extra_km_rate' => 'nullable|numeric|min:0',
        ]);

        $total = (float) $request->drop_km - (float) $request->pickup_km;
        $extra = max(0, $total - (float) ($request->free_km ?? 0));

        return $this->success([
            'total_km' => $total,
            'extra_km' => $extra,
            'extra_amount' => $extra * (float) ($request->extra_km_rate ?? 0),
        ], 'KM calculated');
    }

    public function damageDetect(Request $request)
    {
        abort_unless($request->user(), 401);
        $data = $request->validate(['booking_id' => 'required|integer|min:1']);
        $booking = \Illuminate\Support\Facades\DB::table('self_drive_bookings')->find($data['booking_id']);
        abort_unless($booking && ((int) $booking->customer_id === (int) $request->user()->id || (!\App\Services\CustomerAppAccess::restricted($request->user()->currentAccessToken()) && $request->user()->canUseAdminLogin())), 404);
        $report = \Illuminate\Support\Facades\DB::table('self_drive_damage_reports')->where('booking_id', $booking->id)->orderByDesc('id')->first();
        return $this->success([
            'booking_id' => $booking->id,
            'status' => $report?->status ?? (config('self_drive_damage.enabled') ? 'awaiting_return_comparison' : 'manual_review'),
            'damage_detected' => $report?->status === 'possible_damage' ? true : ($report?->status === 'no_visible_change' ? false : null),
            'manual_review_required' => $report?->status !== 'no_visible_change',
        ], 'Inspection status; final decision belongs to admin');
    }

    private function customerFromRequest(Request $request): ?User
    {
        $authenticated = auth()->user();

        if ($authenticated instanceof User) {
            return $authenticated;
        }

        if ($request->filled('customer_id')) {
            return User::find((int) $request->customer_id);
        }

        if ($request->filled('mobile')) {
            return User::where('mobile', trim((string) $request->mobile))->first();
        }

        return null;
    }

    private function uploadCustomerDocument(
        Request $request,
        string $fileField,
        string $numberColumn,
        string $frontColumn,
        string $backColumn
    ) {
        $validator = Validator::make($request->all(), [
            'booking_id' => 'required|integer',
            'side' => 'required|in:front,back',
            'document_number' => 'nullable|string|max:50',
            $fileField => 'required|image|mimes:jpg,jpeg,png,webp|max:25600',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $authenticated = $request->user();
        if (! ($authenticated instanceof User)) {
            return $this->error('Please login again', 401);
        }

        $booking = $this->bookingRow($request->booking_id);

        if (! $booking || $booking->vendor_confirmation_status !== 'confirmed') {
            return $this->error('Vendor confirmation is required first', 422);
        }

        if ((int) $booking->customer_id !== (int) $authenticated->id) {
            return $this->error('You are not allowed to upload this booking document', 403);
        }

        $customer = User::find($booking->customer_id);

        if (! $customer) {
            return $this->error('Customer not found', 404);
        }

        $media = app(MediaService::class)->uploadApplicationFile(
            $request->file($fileField), MediaType::Document, $customer,
            $request->side === 'front' ? $frontColumn : $backColumn, 'customer-trip-kyc', [
                'directory' => 'self-drive/private-kyc/'.$customer->id,
                'uploaded_by' => $customer->id,
            ]);
        $path = $media->storedPath();
        $imageColumn = $request->side === 'front' ? $frontColumn : $backColumn;
        $updates = [$imageColumn => $path];

        if ($request->filled('document_number')) {
            $updates[$numberColumn] = trim((string) $request->document_number);
        }

        $customer->update($updates);
        $customer->refresh();

        $kycStatus = $customer->hasCompleteKyc()
            ? User::KYC_UPLOADED
            : User::KYC_NOT_UPLOADED;

        $customer->update(['kyc_status' => $kycStatus]);

        DB::table('self_drive_bookings')->where('id', $booking->id)->update([
            'document_status' => $customer->hasCompleteKyc() ? 'under_verification' : 'partially_uploaded',
            'documents_uploaded_at' => now(),
            'booking_status' => $customer->hasCompleteKyc()
                ? 'documents_under_verification'
                : 'documents_required',
            'updated_at' => now(),
        ]);

        return $this->success([
            'booking_id' => $booking->id,
            'side' => $request->side,
            'path' => $path,
            'customer' => $customer->fresh()->customerProfileData(),
        ], 'Document uploaded successfully');
    }

    private function bookingDates(Request $request): array
    {
        $start = Carbon::parse($request->start_date . ' ' . $request->start_time);
        $end = Carbon::parse($request->end_date . ' ' . $request->end_time);

        if ($start->lt(now()->subMinute())) {
            throw new \Exception('Start time cannot be in the past');
        }

        if ($end->lte($start)) {
            throw new \Exception('End time must be after start time');
        }

        return [$start, $end];
    }

    private function isAvailable(int $vehicleId, Carbon $start, Carbon $end): bool
    {
        return $this->availabilityService->isAvailable(
            $vehicleId,
            $start,
            $end
        );
    }

    private function vehicleData(
        Vehicle $vehicle,
        ?float $distance = null,
        ?string $pickup = null,
        ?Carbon $start = null,
        ?Carbon $end = null
    ): array {
        $hours = $start && $end
            ? max(1, (int) ceil($start->diffInMinutes($end) / 60))
            : null;
        $chargeable = $hours
            ? max($hours, (int) ($vehicle->minimum_booking_hours ?? 1))
            : null;

        return [
            'id' => $vehicle->id,
            'vehicle_type' => $vehicle->vehicle_type,
            'service_type' => $vehicle->service_type,
            'vehicle_name' => $this->vehicleName($vehicle),
            'brand' => $vehicle->car_company_name,
            'model' => $vehicle->model_name,
            'category' => $vehicle->car_classification,
            'fuel_type' => $vehicle->fuel_type,
            'transmission' => $vehicle->transmission,
            'color' => $vehicle->car_color,
            'manufacture_year' => $vehicle->manufacture_year,
            'seats' => (int) ($vehicle->seats ?? 0),
            'bags' => (int) ($vehicle->bags ?? 0),
            'hourly_price' => (float) ($vehicle->hourly_price ?? 0),
            'security_deposit' => (float) ($vehicle->security_deposit ?? 0),
            'minimum_booking_hours' => (int) ($vehicle->minimum_booking_hours ?? 1),
            'front_image' => $vehicle->front_image,
            'back_image' => $vehicle->back_image,
            'interior_image' => $vehicle->interior_image,
            'distance_km' => $distance !== null ? round($distance, 2) : null,
            'pickup_location' => $pickup,
            'selected_hours' => $hours,
            'chargeable_hours' => $chargeable,
            'estimated_amount' => $chargeable
                ? round($chargeable * (float) $vehicle->hourly_price, 2)
                : null,
            'partner' => [
                'id' => $vehicle->transporter?->id,
                'company_name' => $vehicle->transporter?->company_name,
            ],
        ];
    }

    private function secureBookingData(object $booking): array
    {
        $unlocked = $this->vehicleDocumentsUnlocked($booking);
        $vehicle = Vehicle::query()
            ->with('transporter')
            ->find($booking->vehicle_id);
        $customer = User::find($booking->customer_id);
        $transporter = $vehicle?->transporter;

        $vehicleName = $vehicle
            ? $this->vehicleName($vehicle)
            : 'Self Drive Car';

        $pickupAddress = $transporter?->pickup_address
            ?: $transporter?->office_address
            ?: $booking->pickup_location;

        $startAt = $booking->start_datetime
            ? Carbon::parse($booking->start_datetime)
            : null;

        $endAt = $booking->end_datetime
            ? Carbon::parse($booking->end_datetime)
            : null;

        $hourlyPrice = (float) ($booking->hourly_price ?? 0);
        $bookedHours = (int) ($booking->booked_hours ?? 0);
        $rent = $booking->effectiveRentalAmount();
        $deposit = (float) ($booking->security_deposit ?? 0);
        $fullAmount = round($rent + $deposit, 2);
        $paidAmount = (float) ($booking->paid_amount ?? 0);
        $remainingAmount = max(
            0,
            (float) ($booking->remaining_amount ?? ($fullAmount - $paidAmount))
        );

        return [
            'id' => $booking->id,
            'booking_id' => $booking->id,
            'booking_no' => $booking->booking_no,
            'booking_status' => $booking->booking_status,
            'status' => $booking->status,
            'vendor_confirmation_status' =>
                $booking->vendor_confirmation_status,
            'document_status' => $booking->document_status,

            'pickup_location' => $booking->pickup_location,
            'vendor_pickup_address' => $pickupAddress,
            'pickup_address' => $pickupAddress,
            'pickup_latitude' => $transporter?->pickup_latitude
                ?? $booking->pickup_latitude,
            'pickup_longitude' => $transporter?->pickup_longitude
                ?? $booking->pickup_longitude,

            'start_datetime' => $startAt?->toIso8601String(),
            'end_datetime' => $endAt?->toIso8601String(),
            'start_date' => $startAt?->format('Y-m-d'),
            'start_time' => $startAt?->format('H:i'),
            'end_date' => $endAt?->format('Y-m-d'),
            'end_time' => $endAt?->format('H:i'),

            'vehicle_id' => $vehicle?->id,
            'vehicle_name' => $vehicleName,
            'vehicle' => $vehicleName,
            'brand' => $vehicle?->car_company_name,
            'model' => $vehicle?->model_name,
            'fuel_type' => $vehicle?->fuel_type,
            'transmission' => $vehicle?->transmission,

            'customer' => [
                'id' => $customer?->id,
                'name' => $customer?->name,
                'mobile' => $customer?->mobile,
                'email' => $customer?->email,
                'photo' => $customer?->photo,
            ],
            'customer_name' => $customer?->name,
            'mobile' => $customer?->mobile,
            'email' => $customer?->email,

            'hourly_price' => $hourlyPrice,
            'booked_hours' => $bookedHours,
            'chargeable_hours' => $bookedHours,
            'estimated_rent' => $rent,
            'security_deposit' => $deposit,
            'total_amount' => $rent,
            'full_booking_amount' => $fullAmount,
            'grand_total' => $fullAmount,
            'payment_type' => $booking->payment_type,
            'payment_status' => $booking->payment_status,
            'payment_method' => $booking->payment_method,
            'paid_amount' => $paidAmount,
            'remaining_amount' => $remainingAmount,
            'final_amount' => $rent,
            'balance_due' => (float) ($booking->balance_due ?? 0),

            'next_required_step' => $customer?->isKycApproved()
                ? null
                : $customer?->nextRequiredStep(),

            'registration_unlocked' => $unlocked,
            'pickup_otp_generated' => ! empty($booking->pickup_otp),
            'pickup_otp_verified' =>
                ! empty($booking->pickup_otp_verified_at),
            'pickup_inspection_uploaded' =>
                ! empty($booking->pickup_images)
                && $booking->start_km !== null,
            'pickup_images_uploaded' =>
                ! empty($booking->pickup_images),
            'trip_started' => $booking->isRunning(),
            'start_km' => $booking->start_km !== null
                ? (float) $booking->start_km
                : null,
            'end_km' => $booking->end_km !== null
                ? (float) $booking->end_km
                : null,

            'vehicle_number' => $unlocked
                ? $vehicle?->vehicle_number
                : null,
            'documents' => $unlocked ? [
                'rc_image' => $vehicle?->rc_image,
                'insurance_image' => $vehicle?->insurance_image,
                'pollution_image' => $vehicle?->polution_image,
            ] : null,
        ];
    }

    private function unlockedVehicleData(int $vehicleId): array
    {
        $vehicle = Vehicle::find($vehicleId);

        return [
            'vehicle_id' => $vehicle?->id,
            'vehicle_number' => $vehicle?->vehicle_number,
            'documents' => [
                'rc_image' => $vehicle?->rc_image,
                'insurance_image' => $vehicle?->insurance_image,
                'pollution_image' => $vehicle?->polution_image,
            ],
        ];
    }

    private function inspectionUpload(Request $request, bool $pickup)
    {
        $request->validate([
            'booking_id' => 'required',
            'vehicle_id' => 'required|integer|exists:vehicles,id',
            $pickup ? 'pickup_km' : 'drop_km' => 'required|numeric|min:0',
            'fuel_level' => 'nullable|string|max:50',
            'images' => 'required|array|min:1|max:10',
            'images.*' => 'required|image|mimes:jpg,jpeg,png,webp|max:25600',
        ]);

        // Legacy customer-facing inspection route must never bypass assigned-vendor checks.
        return $this->error('Use the assigned vendor inspection workflow.', 403);

        $booking = $this->bookingRow($request->booking_id);

        if (! $booking) {
            return $this->error('Booking not found', 404);
        }

        if ((int) $booking->vehicle_id !== (int) $request->vehicle_id) {
            return $this->error('Selected vehicle does not match booking', 422);
        }

        if ($pickup && empty($booking->pickup_otp_verified_at)) {
            return $this->error('Pickup OTP verification required', 422);
        }

        if (! $pickup && empty($booking->return_otp_verified_at)) {
            return $this->error('End OTP verification required', 422);
        }

        if (
            ! $pickup &&
            (float) $request->drop_km < (float) $booking->start_km
        ) {
            return $this->error('End KM cannot be less than Start KM', 422);
        }

        // Use the existing Media Library optimizer instead of storing raw images.
        // It creates one optimized WebP and registers its booking reference.
        $images = [];
        $bookingModel = SelfDriveBooking::query()->findOrFail($booking->id);
        $mediaService = app(MediaService::class);
        $fieldName = $pickup ? 'pickup_images' : 'drop_images';
        $module = $pickup ? 'self-drive-pickup' : 'self-drive-return';

        foreach ($request->file('images', []) as $image) {
            $media = $mediaService->uploadAndAttach(
                file: $image,
                type: MediaType::Other,
                usable: $bookingModel,
                fieldName: $fieldName,
                module: $module,
                options: [
                    'disk' => 'public',
                    'is_public' => true,
                    'deduplicate' => false,
                    'usage_metadata' => [
                        'booking_id' => $bookingModel->id,
                        'inspection_type' => $pickup ? 'pickup' : 'return',
                    ],
                ],
            );

            // Keep the legacy JSON path format for the vendor app and admin gallery.
            $images[] = $media->storedPath();
        }

        if ($pickup) {
            DB::table('self_drive_bookings')
                ->where('id', $booking->id)
                ->update([
                    'start_km' => $request->pickup_km,
                    'pickup_fuel_level' => $request->fuel_level,
                    'pickup_images' => json_encode($images),
                    'trip_start_datetime' => now(),
                    'booking_status' => 'running',
                    'status' => 'running',
                    'updated_at' => now(),
                ]);
        } else {
            DB::table('self_drive_bookings')
                ->where('id', $booking->id)
                ->update([
                    'end_km' => $request->drop_km,
                    'drop_fuel_level' => $request->fuel_level,
                    'drop_images' => json_encode($images),
                    'booking_status' => 'final_bill_pending',
                    'status' => 'return_pending',
                    'updated_at' => now(),
                ]);
        }

        if ($pickup) {
            $this->bookingService->notifyLifecycleEvent(
                $booking->id,
                'self_drive_trip_started',
                ['start_km' => (float) $request->pickup_km]
            );
        }

        return $this->success([
            'booking_id' => $booking->id,
            'booking_status' => $pickup
                ? 'running'
                : 'final_bill_pending',
            'images' => $images,
            'start_km' => $pickup
                ? (float) $request->pickup_km
                : (float) $booking->start_km,
            'end_km' => $pickup
                ? null
                : (float) $request->drop_km,
        ], $pickup
            ? 'Pickup inspection uploaded and trip started'
            : 'Drop inspection uploaded');
    }

    private function updateBooking(Request $request, array $data, string $message)
    {
        $request->validate(['booking_id' => 'required|integer']);

        if (! $this->bookingRow($request->booking_id)) {
            return $this->error('Booking not found', 404);
        }

        $data['updated_at'] = now();

        DB::table('self_drive_bookings')
            ->where('id', $request->booking_id)
            ->update($data);

        return $this->success([
            'booking_id' => (int) $request->booking_id,
            'booking_status' => $data['booking_status'] ?? null,
        ], $message);
    }

    private function bookingRow($bookingId): ?SelfDriveBooking
    {
        if (! $bookingId) {
            return null;
        }

        $row = SelfDriveBooking::query()
            ->where(function ($query) use ($bookingId): void {
                if (is_numeric($bookingId)) {
                    $query->whereKey((int) $bookingId);
                }

                $query->orWhere('booking_no', (string) $bookingId);
            })
            ->first();
        $actor = auth()->user();
        if ($actor && \App\Services\CustomerAppAccess::restricted($actor->currentAccessToken())
            && $row && (int) $row->customer_id !== (int) $actor->id) return null;
        return $row;
    }

    private function vehicleName(Vehicle $vehicle): string
    {
        return trim(($vehicle->car_company_name ?? '') . ' ' . ($vehicle->model_name ?? ''));
    }

    private function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earth = 6371;
        $lat = deg2rad($lat2 - $lat1);
        $lng = deg2rad($lng2 - $lng1);
        $a = sin($lat / 2) ** 2 +
            cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($lng / 2) ** 2;

        return $earth * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    private function dailyVehiclePrice(Vehicle $vehicle): float
    {
        $dailyPrice = (float) ($vehicle->daily_price ?? 0);

        if ($dailyPrice > 0) {
            return round($dailyPrice, 2);
        }

        return round(
            (float) ($vehicle->hourly_price ?? 0) * 24,
            2
        );
    }

    private function publicImageUrl(?string $path): ?string
    {
        if (blank($path)) {
            return null;
        }

        if (
            str_starts_with($path, 'http://') ||
            str_starts_with($path, 'https://')
        ) {
            return $path;
        }

        $path = ltrim($path, '/');

        if (str_starts_with($path, 'storage/')) {
            return url($path);
        }

        return Storage::disk('public')->url($path);
    }

    private function serviceResponse(array $result)
    {
        $status = (bool) ($result['status'] ?? false);
        $message = (string) ($result['message'] ?? ($status ? 'Success' : 'Request failed'));
        $code = (int) ($result['code'] ?? ($status ? 200 : 422));
        $data = $result['data'] ?? null;

        $response = $status
            ? $this->success($data, $message)
            : $this->error($message, $code);

        if ($status && method_exists($response, 'setStatusCode')) {
            $response->setStatusCode($code);
        }

        return $response;
    }


    public function bikeIndex(Request $request)
    {
        $query = Vehicle::query()->customerVisibleBikeRental();

        foreach (['bike_type', 'fuel_type', 'transmission'] as $field) {
            if ($request->filled($field)) {
                $query->where($field, strtolower(trim((string) $request->input($field))));
            }
        }

        $vehicles = $query->latest('id')->get()
            ->map(fn (Vehicle $vehicle) => $this->bikeVehicleData($vehicle))
            ->values();

        return $this->success($vehicles, 'Bike rental vehicles loaded');
    }

    public function bikeShow(int $id)
    {
        $vehicle = Vehicle::query()->customerVisibleBikeRental()->find($id);

        if (! $vehicle) {
            return $this->error('Bike not found', 404);
        }

        return $this->success($this->bikeVehicleData($vehicle), 'Bike details loaded');
    }

    public function bikeSearch(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'pickup_lat' => 'required|numeric|between:-90,90',
            'pickup_lng' => 'required|numeric|between:-180,180',
            'pickup_location' => 'required|string|max:500',
            'start_date' => 'required|date',
            'start_time' => 'required',
            'end_date' => 'required|date',
            'end_time' => 'required',
            'bike_type' => 'nullable|string|max:40',
            'plan_type' => 'nullable|in:hourly,daily,weekly,monthly',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        try {
            [$start, $end] = $this->bookingDates($request);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        $pickupLat = (float) $request->pickup_lat;
        $pickupLng = (float) $request->pickup_lng;

        $query = Vehicle::query()->with('transporter')->customerVisibleBikeRental();

        if ($request->filled('bike_type')) {
            $query->where('bike_type', strtolower(trim((string) $request->bike_type)));
        }

        $vehicles = $query->get()->map(function (Vehicle $vehicle) use ($pickupLat, $pickupLng, $start, $end) {
            $profile = $vehicle->transporter;
            if (! $profile) {
                return null;
            }

            $lat = $profile->pickup_latitude ?? $profile->pickup_lat;
            $lng = $profile->pickup_longitude ?? $profile->pickup_lng;
            if ($lat === null || $lng === null) {
                return null;
            }

            $distance = $this->distanceKm($pickupLat, $pickupLng, (float) $lat, (float) $lng);
            $radius = (float) ($profile->service_radius_km ?? 40);

            if ($distance > $radius || ! $this->isAvailable($vehicle->id, $start, $end)) {
                return null;
            }

            return $this->bikeVehicleData($vehicle, $distance);
        })->filter()->sortBy('distance_km')->values();

        return $this->success($vehicles, 'Available bikes loaded');
    }

    public function bikeCheckAvailability(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_id' => 'required|integer|exists:vehicles,id',
            'start_date' => 'required|date',
            'start_time' => 'required',
            'end_date' => 'required|date',
            'end_time' => 'required',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        try {
            [$start, $end] = $this->bookingDates($request);
        } catch (\Throwable $e) {
            return $this->error($e->getMessage(), 422);
        }

        $vehicle = Vehicle::query()->customerVisibleBikeRental()->find((int) $request->vehicle_id);

        return $this->success([
            'vehicle_id' => (int) $request->vehicle_id,
            'available' => $vehicle !== null && $this->isAvailable((int) $request->vehicle_id, $start, $end),
        ], 'Availability checked');
    }

    public function bikeBooking(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vehicle_id' => 'required|integer|exists:vehicles,id',
            'pickup_location' => 'required|string|max:500',
            'pickup_latitude' => 'nullable|numeric|between:-90,90',
            'pickup_longitude' => 'nullable|numeric|between:-180,180',
            'start_date' => 'required|date',
            'start_time' => 'required',
            'end_date' => 'required|date',
            'end_time' => 'required',
            'plan_type' => 'required|in:hourly,daily,weekly,monthly',
            'helmet_option' => 'required|in:none,one_included,two',
            'payment_type' => 'required|in:advance,full',
            'customer_note' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->error($validator->errors()->first(), 422);
        }

        $customer = $request->user();
        if (! $customer) {
            return $this->error('Please login again', 401);
        }

        try {
            [$start, $end] = $this->bookingDates($request);
            $booking = DB::transaction(function () use ($request, $customer, $start, $end) {
                $vehicle = Vehicle::query()
                    ->customerVisibleBikeRental()
                    ->lockForUpdate()
                    ->find((int) $request->vehicle_id);

                if (! $vehicle || ! $this->isAvailable($vehicle->id, $start, $end)) {
                    throw new \DomainException('Bike is not available for selected time');
                }

                $pricing = $this->calculateBikePricing(
                    $vehicle,
                    $start,
                    $end,
                    (string) $request->plan_type,
                    (string) $request->helmet_option
                );

                $data = [
                    'booking_no' => $this->generateBikeBookingNumber(),
                    'booking_source' => 'bike_rental',
                    'customer_id' => $customer->id,
                    'vehicle_id' => $vehicle->id,
                    'transporter_profile_id' => $vehicle->transporter_profile_id,
                    'customer_name' => $customer->name,
                    'customer_mobile' => $customer->mobile ?? null,
                    'customer_email' => $customer->email,
                    'pickup_location' => trim((string) $request->pickup_location),
                    'pickup_latitude' => $request->pickup_latitude,
                    'pickup_longitude' => $request->pickup_longitude,
                    'start_datetime' => $start,
                    'end_datetime' => $end,
                    'plan_type' => $request->plan_type,
                    'booked_hours' => $pricing['booked_hours'],
                    'base_rent' => $pricing['base_rent'],
                    'helmet_option' => $request->helmet_option,
                    'helmet_charge' => $pricing['helmet_charge'],
                    'security_deposit' => $pricing['security_deposit'],
                    'discount_amount' => $pricing['discount_amount'],
                    'total_amount' => $pricing['total_amount'],
                    'paid_amount' => 0,
                    'remaining_amount' => $pricing['total_amount'],
                    'payment_type' => $request->payment_type,
                    'payment_status' => 'pending',
                    'booking_status' => 'pending_payment',
                    'status' => 'pending',
                    'customer_note' => $request->customer_note,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];

                $columns = array_flip(Schema::getColumnListing('self_drive_bookings'));
                $data = array_intersect_key($data, $columns);
                $id = DB::table('self_drive_bookings')->insertGetId($data);

                return DB::table('self_drive_bookings')->where('id', $id)->first();
            }, 3);

            return $this->success([
                'id' => $booking->id,
                'booking_id' => $booking->id,
                'booking_no' => $booking->booking_no,
                'booking_source' => 'bike_rental',
                'booking_status' => $booking->booking_status,
                'payment_status' => $booking->payment_status,
                'payment_type' => $booking->payment_type,
                'total_amount' => (float) $booking->total_amount,
                'paid_amount' => (float) $booking->paid_amount,
                'remaining_amount' => (float) $booking->remaining_amount,
            ], 'Bike booking created. Please complete payment.');
        } catch (\DomainException $e) {
            return $this->error($e->getMessage(), 422);
        } catch (\Throwable $e) {
            Log::error('Bike rental booking creation failed', ['exception' => $e]);
            return $this->error('Unable to create bike booking. Please try again.', 500);
        }
    }

    public function bikePendingBooking(Request $request)
    {
        $customer = $request->user();
        if (! $customer) {
            return $this->error('Please login again', 401);
        }

        $query = DB::table('self_drive_bookings')
            ->where('customer_id', $customer->id)
            ->whereNotIn('booking_status', ['completed', 'cancelled']);

        if (Schema::hasColumn('self_drive_bookings', 'booking_source')) {
            $query->where('booking_source', 'bike_rental');
        }

        $booking = $query->latest('id')->first();

        return $this->success($booking, $booking ? 'Pending booking loaded' : 'No pending booking');
    }

    public function bikeCancelBooking(Request $request, $bookingId)
    {
        $customer = $request->user();
        if (! $customer) {
            return $this->error('Please login again', 401);
        }

        $booking = DB::table('self_drive_bookings')
            ->where(function ($q) use ($bookingId) {
                $q->where('id', $bookingId)->orWhere('booking_no', $bookingId);
            })
            ->where('customer_id', $customer->id)
            ->first();

        if (! $booking) {
            return $this->error('Booking not found', 404);
        }

        DB::table('self_drive_bookings')->where('id', $booking->id)->update([
            'booking_status' => 'cancelled',
            'status' => 'cancelled',
            'updated_at' => now(),
        ]);

        return $this->success(['booking_id' => $booking->id], 'Booking cancelled');
    }

    private function generateBikeBookingNumber(): string
    {
        do {
            $bookingNumber = 'BR' . now()->format('YmdHis') . random_int(1000, 9999);
        } while (DB::table('self_drive_bookings')->where('booking_no', $bookingNumber)->exists());

        return $bookingNumber;
    }

    private function calculateBikePricing(Vehicle $vehicle, Carbon $start, Carbon $end, string $plan, string $helmet): array
    {
        $hours = max((int) ($vehicle->minimum_booking_hours ?? 1), (int) ceil($start->diffInMinutes($end) / 60));
        $hourly = (float) ($vehicle->hourly_price ?? 0);
        $daily = (float) ($vehicle->daily_price ?? ($hourly * 24));

        $base = match ($plan) {
            'hourly' => $hours * $hourly,
            'daily' => (int) ceil($hours / 24) * $daily,
            'weekly' => (int) ceil($hours / 168) * ($daily * 7),
            'monthly' => (int) ceil($hours / 720) * ($daily * 30),
        };

        $discountRate = match ($plan) {
            'weekly' => (float) ($vehicle->weekly_discount ?? 20),
            'monthly' => (float) ($vehicle->monthly_discount ?? 30),
            default => 0,
        };

        $discount = round($base * ($discountRate / 100), 2);
        $helmetCharge = $helmet === 'two' ? (float) ($vehicle->second_helmet_charge ?? 0) : 0;
        $security = (float) ($vehicle->security_deposit ?? 0);

        return [
            'booked_hours' => $hours,
            'base_rent' => round($base, 2),
            'discount_amount' => $discount,
            'helmet_charge' => $helmetCharge,
            'security_deposit' => $security,
            'total_amount' => round($base - $discount + $helmetCharge + $security, 2),
        ];
    }

    private function bikeVehicleData(Vehicle $vehicle, ?float $distance = null): array
    {
        // Return public image URLs so Flutter can render bike photos directly.
        $frontImageUrl = $this->publicImageUrl($vehicle->front_image ?? $vehicle->image ?? null);

        $galleryImages = array_values(array_filter([
            $frontImageUrl,
            $this->publicImageUrl($vehicle->back_image),
            $this->publicImageUrl($vehicle->left_side_image),
            $this->publicImageUrl($vehicle->right_side_image),
            $this->publicImageUrl($vehicle->front_left_image),
            $this->publicImageUrl($vehicle->front_right_image),
            $this->publicImageUrl($vehicle->interior_image),
            $this->publicImageUrl($vehicle->front_seats_image),
            $this->publicImageUrl($vehicle->rear_seats_image),
            $this->publicImageUrl($vehicle->boot_image),
        ]));

        return [
            'id' => $vehicle->id,
            'name' => $vehicle->name ?? $this->vehicleName($vehicle),
            'brand' => $vehicle->brand ?? $vehicle->car_company_name,
            'model' => $vehicle->model ?? $vehicle->model_name,
            'registration_number' => $vehicle->vehicle_number ?? $vehicle->registration_number,
            'bike_type' => $vehicle->bike_type,
            'bike_category' => $vehicle->bike_category,
            'vehicle_type' => $vehicle->vehicle_type,
            'service_type' => $vehicle->service_type,
            'fuel_type' => $vehicle->fuel_type,
            'transmission' => $vehicle->transmission,
            'gear_type' => $vehicle->gear_type,
            'engine_cc' => $vehicle->engine_cc,
            'hourly_price' => (float) ($vehicle->hourly_price ?? 0),
            'daily_price' => (float) ($vehicle->daily_price ?? 0),
            'weekly_price' => (float) ($vehicle->weekly_price ?? 0),
            'monthly_price' => (float) ($vehicle->monthly_price ?? 0),
            'weekly_discount' => (float) ($vehicle->weekly_discount ?? 20),
            'monthly_discount' => (float) ($vehicle->monthly_discount ?? 30),
            'security_deposit' => (float) ($vehicle->security_deposit ?? 0),
            'minimum_booking_hours' => (int) ($vehicle->minimum_booking_hours ?? 1),
            'helmet_policy' => $vehicle->helmet_policy,
            'second_helmet_charge' => (float) ($vehicle->second_helmet_charge ?? 0),

            // Keep both keys for backward compatibility with existing Flutter screens.
            'image_url' => $frontImageUrl,
            'front_image_url' => $frontImageUrl,
            'back_image_url' => $this->publicImageUrl($vehicle->back_image),
            'left_side_image_url' => $this->publicImageUrl($vehicle->left_side_image),
            'right_side_image_url' => $this->publicImageUrl($vehicle->right_side_image),
            'front_left_image_url' => $this->publicImageUrl($vehicle->front_left_image),
            'front_right_image_url' => $this->publicImageUrl($vehicle->front_right_image),
            'interior_image_url' => $this->publicImageUrl($vehicle->interior_image),
            'front_seats_image_url' => $this->publicImageUrl($vehicle->front_seats_image),
            'rear_seats_image_url' => $this->publicImageUrl($vehicle->rear_seats_image),
            'boot_image_url' => $this->publicImageUrl($vehicle->boot_image),
            'gallery_images' => $galleryImages,

            'distance_km' => $distance === null ? null : round($distance, 2),
            'transporter_profile_id' => $vehicle->transporter_profile_id,
        ];
    }

}
