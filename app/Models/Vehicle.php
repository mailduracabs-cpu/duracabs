<?php

namespace App\Models;

use App\Models\FleetManagement\TransporterProfile;
use App\Services\WhatsAppService;
use App\Support\DuraImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

class Vehicle extends Model
{
    use HasFactory;

    /*
    |--------------------------------------------------------------------------
    | Service Types
    |--------------------------------------------------------------------------
    */

    public const SERVICE_TAXI = 'taxi';

    public const SERVICE_SELF_DRIVE = 'self_drive';

    public const SERVICE_BIKE_RENTAL = 'bike_rental';

    /*
    |--------------------------------------------------------------------------
    | Vehicle Types
    |--------------------------------------------------------------------------
    */

    public const TYPE_CAR = 'car';

    public const TYPE_BIKE = 'bike';

    public const TYPE_SCOOTER = 'scooter';

    /*
    |--------------------------------------------------------------------------
    | Bike Categories
    |--------------------------------------------------------------------------
    */

    public const BIKE_CATEGORY_COMMUTER = 'commuter';

    public const BIKE_CATEGORY_SPORTS = 'sports';

    public const BIKE_CATEGORY_CRUISER = 'cruiser';

    public const BIKE_CATEGORY_ADVENTURE = 'adventure';

    public const BIKE_CATEGORY_SCOOTER = 'scooter';

    public const BIKE_CATEGORY_ELECTRIC = 'electric';

    /*
    |--------------------------------------------------------------------------
    | Gear Types
    |--------------------------------------------------------------------------
    */

    public const GEAR_MANUAL = 'manual';

    public const GEAR_AUTOMATIC = 'automatic';

    /*
    |--------------------------------------------------------------------------
    | Verification Status
    |--------------------------------------------------------------------------
    */

    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    protected $fillable = [
        // Ownership
        'user_id',
        'transporter_profile_id',

        // Legacy optional vehicle catalogue relation
        'product_id',

        // Service classification
        'service_type',
        'vehicle_type',

        // Vehicle identity
        'vehicle_number',
        'chassis_number',
        'engine_number',
        'insurance_number',

        // Owner information
        'owner_name',

        // Vehicle details
        'car_company_name',
        'model_name',
        'car_classification',
        'car_color',
        'manufacture_year',
        'fuel_type',
        'transmission',
        'seats',
        'bags',
        'insurance_company_name',

        // Rental pricing
        'hourly_price',
        'daily_price',
        'commission_percentage',
        'partner_payout_mode',
        'partner_fixed_rate_per_24h',
        'partner_monthly_amount',
        'partner_joining_date',
        'first_registration_date',
        'partner_agreement_expires_on',
        'rc_expiry_date',
        'gps_expiry_date',

        'weekly_price',
        'monthly_price',
        'security_deposit',
        'minimum_booking_hours',
        'maximum_booking_hours',

        // Rental usage pricing
        'free_km',
        'extra_km_rate',
        'extra_hour_rate',

        // Bike Rental details
        'bike_category',
        'engine_cc',
        'gear_type',
        'helmet_available',
        'included_helmets',
        'maximum_helmets',
        'helmet_charge',
        'fuel_capacity',
        'mileage',

        // Documents
        'rc_image',
        'insurance_image',
        'insurance_expiry_date',
        'puc_expiry_date',
        'polution_image',

        // Media IDs
        'front_media_id',
        'back_media_id',
        'left_side_media_id',
        'right_side_media_id',
        'front_left_media_id',
        'front_right_media_id',
        'interior_media_id',
        'front_seats_media_id',
        'rear_seats_media_id',
        'boot_media_id',
        'rc_media_id',
        'insurance_media_id',
        'pollution_media_id',

        // Vehicle photos
        'front_image',
        'back_image',
        'left_side_image',
        'right_side_image',
        'front_left_image',
        'front_right_image',
        'interior_image',
        'front_seats_image',
        'rear_seats_image',
        'boot_image',

        // Approval and status
        'verification_status',
        'rejection_reason',
        'is_active',
        'is_live',
        'is_verified',
    ];

    protected $casts = [
        'insurance_expiry_date' => 'date:Y-m-d',
        'puc_expiry_date' => 'date:Y-m-d',
        'user_id' => 'integer',
        'transporter_profile_id' => 'integer',
        'product_id' => 'integer',

        'manufacture_year' => 'integer',
        'seats' => 'integer',
        'bags' => 'integer',
        'engine_cc' => 'integer',

        'front_media_id' => 'integer',
        'back_media_id' => 'integer',
        'left_side_media_id' => 'integer',
        'right_side_media_id' => 'integer',
        'front_left_media_id' => 'integer',
        'front_right_media_id' => 'integer',
        'interior_media_id' => 'integer',
        'front_seats_media_id' => 'integer',
        'rear_seats_media_id' => 'integer',
        'boot_media_id' => 'integer',
        'rc_media_id' => 'integer',
        'insurance_media_id' => 'integer',
        'pollution_media_id' => 'integer',

        'hourly_price' => 'decimal:2',
        'daily_price' => 'decimal:2',
        'commission_percentage' => 'decimal:2',
        'partner_fixed_rate_per_24h' => 'decimal:2',
        'partner_monthly_amount' => 'decimal:2',
        'partner_joining_date' => 'date:Y-m-d',
        'first_registration_date' => 'date:Y-m-d',
        'partner_agreement_expires_on' => 'date:Y-m-d',
        'rc_expiry_date' => 'date:Y-m-d',
        'gps_expiry_date' => 'date:Y-m-d',

        'weekly_price' => 'decimal:2',
        'monthly_price' => 'decimal:2',
        'security_deposit' => 'decimal:2',

        'free_km' => 'decimal:2',
        'extra_km_rate' => 'decimal:2',
        'extra_hour_rate' => 'decimal:2',
        'helmet_charge' => 'decimal:2',
        'fuel_capacity' => 'decimal:2',
        'mileage' => 'decimal:2',

        'minimum_booking_hours' => 'integer',
        'maximum_booking_hours' => 'integer',
        'included_helmets' => 'integer',
        'maximum_helmets' => 'integer',

        'helmet_available' => 'boolean',
        'is_active' => 'boolean',
        'is_live' => 'boolean',
        'is_verified' => 'boolean',
    ];

    /*
    |--------------------------------------------------------------------------
    | Static Options
    |--------------------------------------------------------------------------
    */

    public static function serviceTypeOptions(): array
    {
        return [
            self::SERVICE_TAXI => 'Taxi With Driver',
            self::SERVICE_SELF_DRIVE => 'Self Drive Car',
            self::SERVICE_BIKE_RENTAL => 'Bike Rental',
        ];
    }

    public static function vehicleTypeOptions(): array
    {
        return [
            self::TYPE_CAR => 'Car',
            self::TYPE_BIKE => 'Bike',
            self::TYPE_SCOOTER => 'Scooter',
        ];
    }

    public static function bikeCategoryOptions(): array
    {
        return [
            self::BIKE_CATEGORY_COMMUTER => 'Commuter',
            self::BIKE_CATEGORY_SPORTS => 'Sports',
            self::BIKE_CATEGORY_CRUISER => 'Cruiser',
            self::BIKE_CATEGORY_ADVENTURE => 'Adventure',
            self::BIKE_CATEGORY_SCOOTER => 'Scooter',
            self::BIKE_CATEGORY_ELECTRIC => 'Electric',
        ];
    }

    public static function gearTypeOptions(): array
    {
        return [
            self::GEAR_MANUAL => 'Manual',
            self::GEAR_AUTOMATIC => 'Automatic',
        ];
    }

    public static function verificationStatusOptions(): array
    {
        return [
            self::STATUS_PENDING => 'Pending',
            self::STATUS_APPROVED => 'Approved',
            self::STATUS_REJECTED => 'Rejected',
        ];
    }

    /*
    |--------------------------------------------------------------------------
    | Vehicle Number Normalization
    |--------------------------------------------------------------------------
    |
    | UP80 CT 1831
    | UP80-CT-1831
    | up80ct1831
    |
    | Database me sab UP80CT1831 ke roop me save honge.
    |
    */

    public function setVehicleNumberAttribute(?string $value): void
    {
        if (blank($value)) {
            $this->attributes['vehicle_number'] = null;
            if (\Illuminate\Support\Facades\Schema::hasColumn('vehicles', 'vehicle_registration_key')) {
                $this->attributes['vehicle_registration_key'] = null;
            }

            return;
        }

        $this->attributes['vehicle_number'] = strtoupper(
            preg_replace('/[^A-Za-z0-9]/', '', trim($value))
        );
        if (\Illuminate\Support\Facades\Schema::hasColumn('vehicles', 'vehicle_registration_key')) {
            $this->attributes['vehicle_registration_key'] = $this->attributes['vehicle_number'];
        }
    }

    public function setChassisNumberAttribute(?string $value): void
    {
        $this->attributes['chassis_number'] = filled($value)
            ? strtoupper(preg_replace('/\s+/', '', trim($value)))
            : null;
    }

    public function setEngineNumberAttribute(?string $value): void
    {
        $this->attributes['engine_number'] = filled($value)
            ? strtoupper(preg_replace('/\s+/', '', trim($value)))
            : null;
    }

    public function setServiceTypeAttribute(?string $value): void
    {
        $serviceType = strtolower(trim((string) $value));

        $allowedTypes = array_keys(self::serviceTypeOptions());

        $this->attributes['service_type'] = in_array(
            $serviceType,
            $allowedTypes,
            true
        )
            ? $serviceType
            : self::SERVICE_TAXI;
    }

    public function setVehicleTypeAttribute(?string $value): void
    {
        $vehicleType = strtolower(trim((string) $value));

        $allowedTypes = array_keys(self::vehicleTypeOptions());

        $this->attributes['vehicle_type'] = in_array(
            $vehicleType,
            $allowedTypes,
            true
        )
            ? $vehicleType
            : self::TYPE_CAR;
    }

    public function setBikeCategoryAttribute(?string $value): void
    {
        if (blank($value)) {
            $this->attributes['bike_category'] = null;

            return;
        }

        $category = strtolower(trim($value));

        $allowedCategories = array_keys(self::bikeCategoryOptions());

        $this->attributes['bike_category'] = in_array(
            $category,
            $allowedCategories,
            true
        )
            ? $category
            : null;
    }

    public function setGearTypeAttribute(?string $value): void
    {
        if (blank($value)) {
            $this->attributes['gear_type'] = null;

            return;
        }

        $gearType = strtolower(trim($value));

        $allowedGearTypes = array_keys(self::gearTypeOptions());

        $this->attributes['gear_type'] = in_array(
            $gearType,
            $allowedGearTypes,
            true
        )
            ? $gearType
            : null;
    }

    /*
    |--------------------------------------------------------------------------
    | Relationships
    |--------------------------------------------------------------------------
    */

    public function frontMedia(): BelongsTo
    {
        return $this->belongsTo(
            AppMedia::class,
            'front_media_id'
        );
    }

    public function backMedia(): BelongsTo
    {
        return $this->belongsTo(
            AppMedia::class,
            'back_media_id'
        );
    }

    public function leftSideMedia(): BelongsTo
    {
        return $this->belongsTo(AppMedia::class, 'left_side_media_id');
    }

    public function rightSideMedia(): BelongsTo
    {
        return $this->belongsTo(AppMedia::class, 'right_side_media_id');
    }

    public function frontLeftMedia(): BelongsTo
    {
        return $this->belongsTo(AppMedia::class, 'front_left_media_id');
    }

    public function frontRightMedia(): BelongsTo
    {
        return $this->belongsTo(AppMedia::class, 'front_right_media_id');
    }

    public function interiorMedia(): BelongsTo
    {
        return $this->belongsTo(
            AppMedia::class,
            'interior_media_id'
        );
    }

    public function frontSeatsMedia(): BelongsTo
    {
        return $this->belongsTo(AppMedia::class, 'front_seats_media_id');
    }

    public function rearSeatsMedia(): BelongsTo
    {
        return $this->belongsTo(AppMedia::class, 'rear_seats_media_id');
    }

    public function bootMedia(): BelongsTo
    {
        return $this->belongsTo(AppMedia::class, 'boot_media_id');
    }

    public function rcMedia(): BelongsTo
    {
        return $this->belongsTo(
            AppMedia::class,
            'rc_media_id'
        );
    }

    public function insuranceMedia(): BelongsTo
    {
        return $this->belongsTo(
            AppMedia::class,
            'insurance_media_id'
        );
    }

    public function pollutionMedia(): BelongsTo
    {
        return $this->belongsTo(
            AppMedia::class,
            'pollution_media_id'
        );
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function transporter(): BelongsTo
    {
        return $this->belongsTo(
            TransporterProfile::class,
            'transporter_profile_id'
        );
    }

    /**
     * Existing website compatibility ke liye legacy relation.
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * Self Drive aur Bike Rental booking engine dono vehicle_id use karenge.
     */
    public function selfDriveBookings(): HasMany
    {
        return $this->hasMany(
            SelfDriveBooking::class,
            'vehicle_id'
        );
    }

    public function selfDriveOrders(): HasMany
    {
        return $this->hasMany(Order::class, 'vehicle_id');
    }

    public function scopeAvailableForRentalPeriod(
        Builder $query,
        \Carbon\Carbon $start,
        \Carbon\Carbon $end,
        ?int $excludeBookingId = null,
    ): Builder {
        return $query
            ->whereDoesntHave('selfDriveBookings', fn (Builder $query) => $query->blockingRentalPeriod($start, $end)
                ->when($excludeBookingId, fn (Builder $query, int $id) => $query->whereKeyNot($id)))
            ->whereDoesntHave('selfDriveOrders', fn (Builder $query) => $query->blockingRentalPeriod($start, $end));
    }

    /*
    |--------------------------------------------------------------------------
    | Vehicle Image URL Accessors
    |--------------------------------------------------------------------------
    */

    public function getFrontImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('frontMedia', 'front_image');
    }

    public function getBackImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('backMedia', 'back_image');
    }

    public function getLeftSideImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('leftSideMedia', 'left_side_image');
    }

    public function getRightSideImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('rightSideMedia', 'right_side_image');
    }

    public function getFrontLeftImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('frontLeftMedia', 'front_left_image');
    }

    public function getFrontRightImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('frontRightMedia', 'front_right_image');
    }

    public function getInteriorImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('interiorMedia', 'interior_image');
    }

    public function getFrontSeatsImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('frontSeatsMedia', 'front_seats_image');
    }

    public function getRearSeatsImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('rearSeatsMedia', 'rear_seats_image');
    }

    public function getBootImageUrlAttribute(): ?string
    {
        return $this->resolveVehicleImageUrl('bootMedia', 'boot_image');
    }

    protected function resolveVehicleImageUrl(
        string $relation,
        string $legacyField
    ): ?string {
        $media = $this->relationLoaded($relation)
            ? $this->getRelation($relation)
            : $this->{$relation};

        if ($media instanceof AppMedia) {
            return $media->medium_url
                ?: $media->large_url
                ?: $media->original_url
                ?: $media->url;
        }

        $legacyPath = $this->getAttribute($legacyField);

        return filled($legacyPath)
            ? DuraImage::url((string) $legacyPath)
            : null;
    }

    public function getGalleryImagesAttribute(): array
    {
        $images = [
            ['key' => 'front', 'title' => 'Front View', 'url' => $this->front_image_url],
            ['key' => 'back', 'title' => 'Back View', 'url' => $this->back_image_url],
            ['key' => 'left_side', 'title' => 'Left Side View', 'url' => $this->left_side_image_url],
            ['key' => 'right_side', 'title' => 'Right Side View', 'url' => $this->right_side_image_url],
            ['key' => 'front_left', 'title' => 'Front Left Angle', 'url' => $this->front_left_image_url],
            ['key' => 'front_right', 'title' => 'Front Right Angle', 'url' => $this->front_right_image_url],
            [
                'key' => 'interior',
                'title' => $this->isBikeRental() ? 'Side / Dashboard View' : 'Interior / Dashboard',
                'url' => $this->interior_image_url,
            ],
            ['key' => 'front_seats', 'title' => 'Front Seats', 'url' => $this->front_seats_image_url],
            ['key' => 'rear_seats', 'title' => 'Rear Seats', 'url' => $this->rear_seats_image_url],
            ['key' => 'boot', 'title' => 'Boot / Luggage Area', 'url' => $this->boot_image_url],
        ];

        return array_values(array_filter(
            $images,
            static fn (array $image): bool => filled($image['url'] ?? null)
        ));
    }

    public function getDisplayNameAttribute(): string
    {
        return static::getVehicleDisplayName($this);
    }

    public function getServiceTypeLabelAttribute(): string
    {
        return self::serviceTypeOptions()[$this->service_type]
            ?? ucfirst(str_replace('_', ' ', (string) $this->service_type));
    }

    public function getVehicleTypeLabelAttribute(): string
    {
        return self::vehicleTypeOptions()[$this->vehicle_type]
            ?? ucfirst((string) $this->vehicle_type);
    }

    public function getBikeCategoryLabelAttribute(): ?string
    {
        if (blank($this->bike_category)) {
            return null;
        }

        return self::bikeCategoryOptions()[$this->bike_category]
            ?? ucfirst(str_replace('_', ' ', $this->bike_category));
    }

    /*
    |--------------------------------------------------------------------------
    | Query Scopes
    |--------------------------------------------------------------------------
    */

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('is_live', true);
    }

    public function scopeVerified(Builder $query): Builder
    {
        return $query->where('is_verified', true);
    }

    public function scopePending(Builder $query): Builder
    {
        return $query->where(
            'verification_status',
            self::STATUS_PENDING
        );
    }

    public function scopeApproved(Builder $query): Builder
    {
        return $query->where(
            'verification_status',
            self::STATUS_APPROVED
        );
    }

    public function scopeRejected(Builder $query): Builder
    {
        return $query->where(
            'verification_status',
            self::STATUS_REJECTED
        );
    }

    public function scopeTaxi(Builder $query): Builder
    {
        return $query->where(
            'service_type',
            self::SERVICE_TAXI
        );
    }

    public function scopeSelfDrive(Builder $query): Builder
    {
        return $query->where(
            'service_type',
            self::SERVICE_SELF_DRIVE
        );
    }

    public function scopeBikeRental(Builder $query): Builder
    {
        return $query->where(
            'service_type',
            self::SERVICE_BIKE_RENTAL
        );
    }

    public function scopeCars(Builder $query): Builder
    {
        return $query->where(
            'vehicle_type',
            self::TYPE_CAR
        );
    }

    public function scopeBikes(Builder $query): Builder
    {
        return $query->whereIn('vehicle_type', [
            self::TYPE_BIKE,
            self::TYPE_SCOOTER,
        ]);
    }

    public function scopeByServiceType(
        Builder $query,
        string $serviceType
    ): Builder {
        return $query->where('service_type', $serviceType);
    }

    public function scopeByVehicleType(
        Builder $query,
        string $vehicleType
    ): Builder {
        return $query->where('vehicle_type', $vehicleType);
    }

    public function scopeOwnedByPartner(
        Builder $query,
        int $transporterProfileId
    ): Builder {
        return $query->where(
            'transporter_profile_id',
            $transporterProfileId
        );
    }

    /**
     * Customer ko sirf approved aur active vehicles dikhengi.
     */
    public function scopeAttachmentValid(Builder $query): Builder
    {
        if (! \Illuminate\Support\Facades\Schema::hasColumn('vehicles', 'partner_agreement_expires_on')) return $query;

        return $query->where(function (Builder $q): void {
            $q->where('service_type', '!=', self::SERVICE_SELF_DRIVE)
                ->orWhereNull('partner_agreement_expires_on')
                ->orWhere('partner_agreement_expires_on', '>', \App\Services\VendorLifecycleClock::today()->toDateString());
        });
    }

    public function attachmentIsExpired(): bool
    {
        return $this->isSelfDrive() && $this->partner_agreement_expires_on
            && $this->partner_agreement_expires_on->toDateString() <= \App\Services\VendorLifecycleClock::today()->toDateString();
    }

    public function attachmentDaysRemaining(): ?int
    {
        if (! $this->partner_agreement_expires_on) return null;
        return (int) \App\Services\VendorLifecycleClock::today()->diffInDays(
            \App\Services\VendorLifecycleClock::date($this->partner_agreement_expires_on->toDateString()), false
        );
    }

    public function scopeAvailableForCustomer(Builder $query): Builder
    {
        return $query->attachmentValid()
            ->where(
                'verification_status',
                self::STATUS_APPROVED
            )
            ->where('is_active', true);
    }

    /**
     * Rental customer listing ke liye approved, active, live aur verified.
     */
    public function scopeAvailableForRental(Builder $query): Builder
    {
        return $query->attachmentValid()
            ->whereIn('service_type', [
                self::SERVICE_SELF_DRIVE,
                self::SERVICE_BIKE_RENTAL,
            ])
            ->where(
                'verification_status',
                self::STATUS_APPROVED
            )
            ->where('is_active', true)
            ->where('is_live', true)
            ->where('is_verified', true);
    }

    /**
     * Customer-facing Bike Rental listing.
     *
     * Only approved, active, live, and verified bike-rental vehicles
     * should be returned to customers.
     */
    public function scopeCustomerVisibleBikeRental(Builder $query): Builder
    {
        return $query
            ->where('service_type', self::SERVICE_BIKE_RENTAL)
            ->whereIn('vehicle_type', [
                self::TYPE_BIKE,
                self::TYPE_SCOOTER,
            ])
            ->where('verification_status', self::STATUS_APPROVED)
            ->where('is_active', true)
            ->where('is_live', true)
            ->where('is_verified', true);
    }

    /*
    |--------------------------------------------------------------------------
    | Service Helpers
    |--------------------------------------------------------------------------
    */

    public function isTaxi(): bool
    {
        return $this->service_type === self::SERVICE_TAXI;
    }

    public function isSelfDrive(): bool
    {
        return $this->service_type === self::SERVICE_SELF_DRIVE;
    }

    public function isBikeRental(): bool
    {
        return $this->service_type === self::SERVICE_BIKE_RENTAL;
    }

    public function isRentalVehicle(): bool
    {
        return $this->isSelfDrive() || $this->isBikeRental();
    }

    public function isCar(): bool
    {
        return $this->vehicle_type === self::TYPE_CAR;
    }

    public function isBike(): bool
    {
        return in_array(
            $this->vehicle_type,
            [
                self::TYPE_BIKE,
                self::TYPE_SCOOTER,
            ],
            true
        );
    }

    public function isScooter(): bool
    {
        return $this->vehicle_type === self::TYPE_SCOOTER;
    }

    public function isElectricBike(): bool
    {
        return $this->isBikeRental()
            && $this->bike_category === self::BIKE_CATEGORY_ELECTRIC;
    }

    public function hasHelmet(): bool
    {
        return $this->isBikeRental()
            && (bool) $this->helmet_available;
    }

    public function hasUnlimitedKm(): bool
    {
        return (float) $this->free_km <= 0;
    }

    /*
    |--------------------------------------------------------------------------
    | Status Helpers
    |--------------------------------------------------------------------------
    */

    public function isPending(): bool
    {
        return $this->verification_status === self::STATUS_PENDING;
    }

    public function isApproved(): bool
    {
        return $this->verification_status === self::STATUS_APPROVED;
    }

    public function isRejected(): bool
    {
        return $this->verification_status === self::STATUS_REJECTED;
    }

    public function canBeShownToCustomer(): bool
    {
        return $this->isApproved()
            && ! $this->attachmentIsExpired()
            && (bool) $this->is_active;
    }

    public function canBeBookedForRental(): bool
    {
        return $this->isRentalVehicle()
            && ! $this->attachmentIsExpired()
            && $this->isApproved()
            && (bool) $this->is_active
            && (bool) $this->is_live
            && (bool) $this->is_verified;
    }

    /*
    |--------------------------------------------------------------------------
    | Rental Pricing Helpers
    |--------------------------------------------------------------------------
    */

    public function getHourlyRate(): float
    {
        return max(0, (float) $this->hourly_price);
    }

    public function getDailyRate(): float
    {
        return max(0, (float) $this->daily_price);
    }

    public function getWeeklyRate(): float
    {
        $weeklyPrice = (float) $this->weekly_price;

        if ($weeklyPrice > 0) {
            return $weeklyPrice;
        }

        $dailyPrice = $this->getDailyRate();

        if ($dailyPrice <= 0) {
            return 0;
        }

        // Default weekly discount: 20%.
        return round(($dailyPrice * 7) * 0.80, 2);
    }

    public function getMonthlyRate(): float
    {
        $monthlyPrice = (float) $this->monthly_price;

        if ($monthlyPrice > 0) {
            return $monthlyPrice;
        }

        $dailyPrice = $this->getDailyRate();

        if ($dailyPrice <= 0) {
            return 0;
        }

        // Default monthly discount: 30%.
        return round(($dailyPrice * 30) * 0.70, 2);
    }

    /**
     * Return the authoritative quote for the rental plan selected by the customer.
     * Admin-entered weekly/monthly rates are used before the model fallbacks.
     */
    public function getRentalQuote(string $plan, int $selectedHours): array
    {
        $plan = in_array($plan, ['hourly', 'daily', 'weekly', 'monthly'], true)
            ? $plan
            : 'daily';
        $selectedHours = max(1, $selectedHours);
        $minimumHours = max(1, (int) ($this->minimum_booking_hours ?? 1));
        $dailyRate = $this->getDailyRate();

        $configuration = match ($plan) {
            'hourly' => [$this->getHourlyRate(), 1, 'hour', 1],
            'weekly' => [$this->getWeeklyRate(), 168, '7 days', 168],
            'monthly' => [$this->getMonthlyRate(), 720, '30 days', 720],
            default => [$dailyRate, 24, 'day', 24],
        };

        [$rate, $unitHours, $unitLabel, $minimumPlanHours] = $configuration;
        $billableHours = max($selectedHours, $minimumHours, $minimumPlanHours);
        $units = max(1, (int) ceil($billableHours / $unitHours));
        $total = round($rate * $units, 2);
        $regularTotal = match ($plan) {
            'weekly' => $dailyRate > 0 ? round($dailyRate * 7 * $units, 2) : $total,
            'monthly' => $dailyRate > 0 ? round($dailyRate * 30 * $units, 2) : $total,
            default => $total,
        };
        $saving = max(0, round($regularTotal - $total, 2));

        return [
            'plan' => $plan,
            'rate' => round($rate, 2),
            'unit_hours' => $unitHours,
            'unit_label' => $unitLabel,
            'units' => $units,
            'selected_hours' => $selectedHours,
            'billable_hours' => $billableHours,
            'minimum_hours' => max($minimumHours, $minimumPlanHours),
            'regular_total' => $regularTotal,
            'saving' => $saving,
            'saving_percentage' => $regularTotal > 0
                ? (int) round(($saving / $regularTotal) * 100)
                : 0,
            'total' => $total,
            'is_available' => $rate > 0,
        ];
    }

    public function getSecurityDepositAmount(): float
    {
        return max(0, (float) $this->security_deposit);
    }

    public function getExtraKmRate(): float
    {
        return max(0, (float) $this->extra_km_rate);
    }

    public function getExtraHourRate(): float
    {
        return max(0, (float) $this->extra_hour_rate);
    }

    public function getHelmetChargeAmount(): float
    {
        return max(0, (float) $this->helmet_charge);
    }

    public function calculateHelmetCharge(int $requestedHelmets): float
    {
        if (! $this->isBikeRental() || ! $this->helmet_available) {
            return 0;
        }

        $requestedHelmets = max(0, $requestedHelmets);

        $maximumHelmets = max(
            0,
            (int) $this->maximum_helmets
        );

        $includedHelmets = max(
            0,
            (int) $this->included_helmets
        );

        if ($maximumHelmets > 0) {
            $requestedHelmets = min(
                $requestedHelmets,
                $maximumHelmets
            );
        }

        $chargeableHelmets = max(
            0,
            $requestedHelmets - $includedHelmets
        );

        return round(
            $chargeableHelmets * $this->getHelmetChargeAmount(),
            2
        );
    }

    /*
    |--------------------------------------------------------------------------
    | Model Events
    |--------------------------------------------------------------------------
    */

    /** Blank legacy records use percentage; unknown nonblank values remain invalid. */
    public static function normalizePartnerPayoutMode(mixed $mode): string
    {
        return blank($mode) ? 'percentage' : (string) $mode;
    }

    /** Store a real calendar date, independently of the row creation date. */
    public function setPartnerJoiningDateAttribute(mixed $value): void
    {
        if ($value instanceof \DateTimeInterface) {
            $value = $value->format('Y-m-d');
        }
        $value = blank($value) ? null : $value;
        \Illuminate\Support\Facades\Validator::make(
            ['partner_joining_date' => $value],
            ['partner_joining_date' => ['nullable', 'date_format:Y-m-d']]
        )->validate();
        $this->attributes['partner_joining_date'] = $value;
    }

    public function setFirstRegistrationDateAttribute(mixed $value): void
    {
        if ($value instanceof \DateTimeInterface) $value = $value->format('Y-m-d');
        $value = blank($value) ? null : $value;
        \Illuminate\Support\Facades\Validator::make(['first_registration_date' => $value], ['first_registration_date' => ['nullable', 'date_format:Y-m-d']])->validate();
        $this->attributes['first_registration_date'] = $value;
    }

    public function setPartnerAgreementExpiresOnAttribute(mixed $value): void
    {
        if ($value instanceof \DateTimeInterface) $value = $value->format('Y-m-d');
        $value = blank($value) ? null : $value;
        \Illuminate\Support\Facades\Validator::make(['partner_agreement_expires_on' => $value], ['partner_agreement_expires_on' => ['nullable', 'date_format:Y-m-d']])->validate();
        $this->attributes['partner_agreement_expires_on'] = $value;
    }

    public function setRcExpiryDateAttribute(mixed $value): void
    {
        if ($value instanceof \DateTimeInterface) $value = $value->format('Y-m-d');
        $value = blank($value) ? null : $value;
        \Illuminate\Support\Facades\Validator::make(['rc_expiry_date' => $value], ['rc_expiry_date' => ['nullable', 'date_format:Y-m-d']])->validate();
        $this->attributes['rc_expiry_date'] = $value;
    }

    public function setGpsExpiryDateAttribute(mixed $value): void
    {
        if ($value instanceof \DateTimeInterface) $value = $value->format('Y-m-d');
        $value = blank($value) ? null : $value;
        \Illuminate\Support\Facades\Validator::make(['gps_expiry_date' => $value], ['gps_expiry_date' => ['nullable', 'date_format:Y-m-d']])->validate();
        $this->attributes['gps_expiry_date'] = $value;
    }

    /** Calendar-month anniversaries, never a fixed 30-day interval. */
    public function partnerMonthlySchedule(?string $asOf = null): ?array
    {
        if (self::normalizePartnerPayoutMode($this->partner_payout_mode) !== 'monthly'
            || ! $this->partner_joining_date) {
            return null;
        }

        return \App\Services\VendorMonthlySchedule::forDate(
            $this->partner_joining_date->format('Y-m-d'), $asOf
        );
    }

    public function partnerPayoutTerms(): array
    {
        $mode = self::normalizePartnerPayoutMode($this->partner_payout_mode);
        return [
            'version' => 2, 'mode' => $mode, 'vehicle_id' => $this->id,
            'commission_percentage' => number_format((float) ($this->commission_percentage ?? 30), 2, '.', ''),
            'fixed_rate_per_24h' => $mode === 'fixed' ? $this->partner_fixed_rate_per_24h : null,
            'monthly_amount' => $mode === 'monthly' ? $this->partner_monthly_amount : null,
            'joining_date' => $this->partner_joining_date?->format('Y-m-d'),
        ];
    }

    public function partnerPricingPolicy(): array
    {
        $terms = $this->partnerPayoutTerms();
        $percentage = $terms['mode'] === 'percentage';
        return [
            'payout_mode' => $terms['mode'],
            'can_edit_rental_prices' => $this->isSelfDrive() && $percentage,
            'vendor_share_percentage' => $percentage ? round(100 - (float) $terms['commission_percentage'], 2) : null,
            'vendor_rate_per_24h' => $terms['mode'] === 'fixed' ? $terms['fixed_rate_per_24h'] : null,
            'vendor_monthly_amount' => $terms['mode'] === 'monthly' ? $terms['monthly_amount'] : null,
        ];
    }

    private function validatePartnerPayoutPolicy(): void
    {
        if (! $this->isSelfDrive()) return;
        $user = auth()->user();
        $admin = $user && $user->canUseAdminLogin();
        if ($user && ! $admin && $this->exists) {
            foreach (['partner_payout_mode', 'partner_fixed_rate_per_24h', 'partner_monthly_amount', 'partner_joining_date', 'partner_agreement_expires_on', 'commission_percentage'] as $field) {
                if ($this->isDirty($field)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([$field => 'Only admin can change vendor payout terms.']);
                }
            }
            if (in_array(self::normalizePartnerPayoutMode($this->getRawOriginal('partner_payout_mode')), ['fixed', 'monthly'], true)) {
                foreach (['daily_price', 'hourly_price', 'weekly_price', 'monthly_price', 'security_deposit'] as $field) {
                    if ($this->isDirty($field)) {
                        throw \Illuminate\Validation\ValidationException::withMessages([$field => 'Fixed and monthly agreement prices are managed by admin.']);
                    }
                }
            }
        }
        if ($user && ! $admin && ! $this->exists) {
            $this->partner_payout_mode = 'percentage';
            $this->partner_fixed_rate_per_24h = null;
            $this->partner_monthly_amount = null;
            $this->partner_joining_date = null;
            $this->commission_percentage = 30;
        }
        $mode = self::normalizePartnerPayoutMode($this->partner_payout_mode);
        if (! in_array($mode, ['fixed', 'percentage', 'monthly'], true)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['partner_payout_mode' => 'Select Percentage, Fixed per 24 hours, or Monthly fixed.']);
        }
        // Persist the fallback too, so it survives save/reopen of old blank records.
        $this->partner_payout_mode = $mode;
        if ($mode === 'fixed') {
            \App\Services\PartnerRentalPayoutCalculator::fixed((string) $this->partner_fixed_rate_per_24h, 86400);
        } elseif ($mode === 'monthly') {
            \App\Services\PartnerRentalPayoutCalculator::monthly((string) $this->partner_monthly_amount);
        } else {
            \App\Services\PartnerRentalPayoutCalculator::percentage('1.00', (string) ($this->commission_percentage ?? 30));
        }
        \App\Services\VehicleAgreementPolicy::validate($this);
    }

    protected static function booted(): void
    {
        static::creating(function (Vehicle $vehicle): void {
            if (blank($vehicle->verification_status)) {
                $vehicle->verification_status = self::STATUS_PENDING;
            }

            if (blank($vehicle->service_type)) {
                $vehicle->service_type = self::SERVICE_TAXI;
            }

            $vehicle->validatePartnerPayoutPolicy();

            if (blank($vehicle->vehicle_type)) {
                $vehicle->vehicle_type = $vehicle->isBikeRental()
                    ? self::TYPE_BIKE
                    : self::TYPE_CAR;
            }

            if (is_null($vehicle->is_active)) {
                $vehicle->is_active = true;
            }

            if (is_null($vehicle->is_live)) {
                $vehicle->is_live = false;
            }

            if (is_null($vehicle->is_verified)) {
                $vehicle->is_verified = false;
            }

            if (blank($vehicle->minimum_booking_hours)) {
                $vehicle->minimum_booking_hours = 1;
            }

            if ($vehicle->isBikeRental()) {
                static::applyBikeRentalDefaults($vehicle);
            }

            /*
             * Transporter profile se legacy user_id automatically fill karo.
             */
            if (
                blank($vehicle->user_id)
                && filled($vehicle->transporter_profile_id)
            ) {
                $vehicle->user_id = TransporterProfile::query()
                    ->whereKey($vehicle->transporter_profile_id)
                    ->value('user_id');
            }
        });

        static::updating(function (Vehicle $vehicle): void {
            $vehicle->validatePartnerPayoutPolicy();
            if ($vehicle->getAttribute('partner_removed_at') !== null) {
                $vehicle->is_active = false;
                $vehicle->is_live = false;
            }
            if (
                $vehicle->isDirty('verification_status')
                && $vehicle->verification_status !== self::STATUS_REJECTED
            ) {
                $vehicle->rejection_reason = null;
            }

            if (
                $vehicle->isDirty('service_type')
                || $vehicle->isDirty('vehicle_type')
            ) {
                if ($vehicle->isBikeRental()) {
                    static::applyBikeRentalDefaults($vehicle);
                } else {
                    $vehicle->bike_category = null;
                    $vehicle->engine_cc = null;
                    $vehicle->gear_type = null;
                    $vehicle->helmet_available = false;
                    $vehicle->included_helmets = 0;
                    $vehicle->maximum_helmets = 0;
                    $vehicle->helmet_charge = 0;
                }
            }

            if (
                $vehicle->isDirty('verification_status')
                && $vehicle->isApproved()
            ) {
                $vehicle->is_verified = true;
            }

            if (
                $vehicle->isDirty('verification_status')
                && ! $vehicle->isApproved()
            ) {
                $vehicle->is_live = false;
            }
        });

        static::created(function (Vehicle $vehicle): void {
            $vehicle->loadMissing([
                'user',
                'transporter',
                'product',
            ]);

            static::sendPartnerNotification($vehicle);
            static::sendAdminNotification($vehicle);
        });
    }

    protected static function applyBikeRentalDefaults(
        Vehicle $vehicle
    ): void {
        if (! in_array(
            $vehicle->vehicle_type,
            [
                self::TYPE_BIKE,
                self::TYPE_SCOOTER,
            ],
            true
        )) {
            $vehicle->vehicle_type = self::TYPE_BIKE;
        }

        if ((float) $vehicle->security_deposit <= 0) {
            $vehicle->security_deposit = 2000;
        }

        if (is_null($vehicle->helmet_available)) {
            $vehicle->helmet_available = false;
        }

        if (is_null($vehicle->included_helmets)) {
            $vehicle->included_helmets = 0;
        }

        if (
            is_null($vehicle->maximum_helmets)
            || (int) $vehicle->maximum_helmets <= 0
        ) {
            $vehicle->maximum_helmets = 2;
        }

        if ((float) $vehicle->helmet_charge <= 0) {
            $vehicle->helmet_charge = 100;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | WhatsApp Notifications
    |--------------------------------------------------------------------------
    */

    protected static function sendPartnerNotification(
        Vehicle $vehicle
    ): void {
        $mobile = $vehicle->transporter?->mobile
            ?: $vehicle->user?->mobile;

        if (blank($mobile)) {
            return;
        }

        $vehicleName = static::getVehicleDisplayName($vehicle);
        $vehicleNumber = $vehicle->vehicle_number ?: 'Not provided';
        $serviceName = $vehicle->service_type_label;

        $message = "🚗 *Dura Cabs Vehicle Submission Received*\n\n";
        $message .= "Your {$serviceName} vehicle has been submitted successfully.\n\n";
        $message .= "*Service:* {$serviceName}\n";
        $message .= "*Vehicle:* {$vehicleName}\n";
        $message .= "*Registration:* {$vehicleNumber}\n";
        $message .= "*Approval Status:* Pending\n\n";
        $message .= "Our Admin team will verify your vehicle and documents. ";
        $message .= "The vehicle will be visible to customers only after approval.\n\n";
        $message .= "Thank you for partnering with *Dura Cabs*.";

        try {
            WhatsAppService::send($mobile, $message);
        } catch (\Throwable $exception) {
            Log::error(
                'Partner vehicle WhatsApp notification failed.',
                [
                    'vehicle_id' => $vehicle->id,
                    'service_type' => $vehicle->service_type,
                    'mobile' => $mobile,
                    'error' => $exception->getMessage(),
                ]
            );
        }
    }

    protected static function sendAdminNotification(
        Vehicle $vehicle
    ): void {
        $adminMobile = env('ADMIN_MOBILE');

        if (blank($adminMobile)) {
            return;
        }

        $partnerName = $vehicle->transporter?->company_name
            ?: $vehicle->user?->name
            ?: 'Partner';

        $partnerMobile = $vehicle->transporter?->mobile
            ?: $vehicle->user?->mobile
            ?: 'N/A';

        $partnerEmail = $vehicle->transporter?->email
            ?: $vehicle->user?->email
            ?: 'N/A';

        $vehicleName = static::getVehicleDisplayName($vehicle);
        $vehicleNumber = $vehicle->vehicle_number ?: 'N/A';
        $serviceName = $vehicle->service_type_label;

        $message = "🚘 *New Dura Cabs Vehicle Submitted*\n\n";
        $message .= "*Service:* {$serviceName}\n";
        $message .= "*Partner:* {$partnerName}\n";
        $message .= "*Mobile:* {$partnerMobile}\n";
        $message .= "*Email:* {$partnerEmail}\n";
        $message .= "*Vehicle:* {$vehicleName}\n";
        $message .= "*Registration:* {$vehicleNumber}\n";
        $message .= "*Status:* Pending Approval\n\n";
        $message .= "Please review the vehicle and documents in the Admin Panel.";

        try {
            WhatsAppService::send($adminMobile, $message);
        } catch (\Throwable $exception) {
            Log::error(
                'Admin vehicle WhatsApp notification failed.',
                [
                    'vehicle_id' => $vehicle->id,
                    'service_type' => $vehicle->service_type,
                    'admin_mobile' => $adminMobile,
                    'error' => $exception->getMessage(),
                ]
            );
        }
    }

    protected static function getVehicleDisplayName(
        Vehicle $vehicle
    ): string {
        $brand = trim((string) $vehicle->car_company_name);
        $model = trim((string) $vehicle->model_name);

        $vehicleName = trim("{$brand} {$model}");

        if (filled($vehicleName)) {
            return $vehicleName;
        }

        return $vehicle->product?->name ?: 'Vehicle';
    }
}
