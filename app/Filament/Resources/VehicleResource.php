<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VehicleResource\Pages;
use App\Forms\Components\DuraImageUpload;
use App\Models\AppMedia;
use App\Models\FleetManagement\TransporterProfile;
use App\Models\User;
use App\Models\Vehicle;
use Filament\Forms;
use Filament\Forms\Components\Grid;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Section;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\HtmlString;

class VehicleResource extends Resource
{
    protected static ?string $model = Vehicle::class;

    protected static ?string $navigationIcon = 'heroicon-o-truck';

    protected static ?string $activeNavigationIcon = 'heroicon-s-truck';

    protected static ?string $navigationLabel = 'Vehicles';

    protected static ?string $modelLabel = 'Vehicle';

    protected static ?string $pluralModelLabel = 'Vehicles';

    protected static ?string $navigationGroup = 'Fleet Management';
    protected static ?int $navigationSort = 3;

    protected static ?string $recordTitleAttribute = 'vehicle_number';

    // Dedicated fleet resources share this form, table and ownership scope.
    protected static ?string $fleetServiceType = null;

    public static function shouldRegisterNavigation(): bool
    {
        // Preserve the existing combined menu in partner/other panels.
        return filament()->getCurrentPanel()?->getId() !== 'admin'
            && parent::shouldRegisterNavigation();
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            /*
            |--------------------------------------------------------------------------
            | Service Classification
            |--------------------------------------------------------------------------
            */

            Section::make('Service and Vehicle Type')
                ->compact()
                ->collapsible()
                ->description(
                    'Choose where this vehicle will be used. Form fields change automatically according to the selected service.'
                )
                ->icon('heroicon-o-squares-2x2')
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 3,
                ])
                ->schema([
                    Select::make('service_type')
                        ->label('Service')
                        ->options(Vehicle::serviceTypeOptions())
                        ->default(static::$fleetServiceType ?? Vehicle::SERVICE_SELF_DRIVE)
                        ->disabled(static::$fleetServiceType !== null)
                        ->dehydrated()
                        ->required()
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(
                            function (
                                mixed $state,
                                Forms\Set $set
                            ): void {
                                if (
                                    $state === Vehicle::SERVICE_BIKE_RENTAL
                                ) {
                                    $set(
                                        'vehicle_type',
                                        Vehicle::TYPE_BIKE
                                    );

                                    $set('seats', 2);
                                    $set('bags', 0);
                                    $set('security_deposit', 2000);
                                    $set('helmet_charge', 100);
                                    $set('maximum_helmets', 2);
                                    $set('minimum_booking_hours', 1);

                                    return;
                                }

                                $set(
                                    'vehicle_type',
                                    Vehicle::TYPE_CAR
                                );

                                if (
                                    $state === Vehicle::SERVICE_SELF_DRIVE
                                ) {
                                    $set(
                                        'minimum_booking_hours',
                                        24
                                    );
                                }
                            }
                        )
                        ->helperText(
                            'Taxi is with driver. Self Drive and Bike Rental are customer-driven rental services.'
                        ),

                    Select::make('vehicle_type')
                        ->label('Vehicle Type')
                        ->options(
                            fn (Forms\Get $get): array =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                                    ? [
                                        Vehicle::TYPE_BIKE => 'Bike',
                                        Vehicle::TYPE_SCOOTER => 'Scooter',
                                    ]
                                    : [
                                        Vehicle::TYPE_CAR => 'Car',
                                    ]
                        )
                        ->default(static::$fleetServiceType === Vehicle::SERVICE_BIKE_RENTAL
                            ? Vehicle::TYPE_BIKE
                            : Vehicle::TYPE_CAR)
                        ->required()
                        ->native(false),

                    Select::make('bike_category')
                        ->label('Bike Category')
                        ->options(Vehicle::bikeCategoryOptions())
                        ->searchable()
                        ->native(false)
                        ->required(
                            fn (Forms\Get $get): bool =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                        )
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                        ),
                ]),

            /*
            |--------------------------------------------------------------------------
            | Ownership and Status
            |--------------------------------------------------------------------------
            */

            Section::make('Ownership and Status')
                ->compact()
                ->collapsible()
                ->collapsed()
                ->description(
                    'Vehicle ownership, verification and customer availability settings.'
                )
                ->icon('heroicon-o-user-circle')
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 4,
                ])
                ->schema([
                    Select::make('user_id')
                        ->label('Transporter')
                        ->options(
                            fn (): array =>
                                User::role('Transporter')
                                    ->orderBy('name')
                                    ->pluck('name', 'id')
                                    ->all()
                        )
                        ->searchable()
                        ->preload()
                        ->required(
                            fn (): bool =>
                                ! static::isPartnerPanel()
                        )
                        ->visible(
                            fn (): bool =>
                                ! static::isPartnerPanel()
                        )
                        ->live()
                        ->afterStateUpdated(
                            function (
                                mixed $state,
                                Forms\Set $set
                            ): void {
                                if (blank($state)) {
                                    $set(
                                        'transporter_profile_id',
                                        null
                                    );

                                    return;
                                }

                                $profileId = TransporterProfile::query()
                                    ->where('user_id', $state)
                                    ->value('id');

                                $set(
                                    'transporter_profile_id',
                                    $profileId
                                );
                            }
                        ),

                    Hidden::make('transporter_profile_id'),

                    Toggle::make('is_active')
                        ->label('Active')
                        ->default(true)
                        ->disabled(
                            fn (): bool =>
                                static::isPartnerPanel()
                        )
                        ->dehydrated()
                        ->helperText(
                            'Inactive vehicles are hidden from customers.'
                        ),

                    Toggle::make('is_live')
                        ->label('Live for Booking')
                        ->default(false)
                        ->disabled(
                            fn (): bool =>
                                static::isPartnerPanel()
                        )
                        ->dehydrated()
                        ->helperText(
                            'Enable after pricing and availability are ready.'
                        ),

                    Toggle::make('is_verified')
                        ->label('Documents Verified')
                        ->default(false)
                        ->disabled(
                            fn (): bool =>
                                static::isPartnerPanel()
                        )
                        ->dehydrated()
                        ->helperText(
                            'Admin confirmation that documents are verified.'
                        ),

                    Select::make('verification_status')
                        ->label('Approval Status')
                        ->options(
                            Vehicle::verificationStatusOptions()
                        )
                        ->default(Vehicle::STATUS_PENDING)
                        ->native(false)
                        ->required()
                        ->live()
                        ->disabled(
                            fn (): bool =>
                                static::isPartnerPanel()
                        )
                        ->dehydrated()
                        ->visible(
                            fn (): bool =>
                                ! static::isPartnerPanel()
                        )
                        ->afterStateUpdated(
                            function (
                                mixed $state,
                                Forms\Set $set
                            ): void {
                                if (
                                    $state === Vehicle::STATUS_APPROVED
                                ) {
                                    $set('is_verified', true);

                                    return;
                                }

                                $set('is_live', false);
                            }
                        ),

                    Textarea::make('rejection_reason')
                        ->label('Rejection Reason')
                        ->rows(3)
                        ->maxLength(1000)
                        ->required(
                            fn (Forms\Get $get): bool =>
                                $get('verification_status')
                                    === Vehicle::STATUS_REJECTED
                        )
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                ! static::isPartnerPanel()
                                && $get('verification_status')
                                    === Vehicle::STATUS_REJECTED
                        )
                        ->columnSpanFull(),
                ]),

            /*
            |--------------------------------------------------------------------------
            | Vehicle Identity
            |--------------------------------------------------------------------------
            */

            Section::make('Vehicle Identity')
                ->compact()
                ->collapsible()
                ->description(
                    'Enter vehicle registration and ownership details.'
                )
                ->icon('heroicon-o-identification')
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 4,
                ])
                ->schema([
                    TextInput::make('vehicle_number')
                        ->label('Registration Number')
                        ->placeholder('UP80CT1831')
                        ->required()
                        ->maxLength(30)
                        ->unique(
                            table: 'vehicles',
                            column: 'vehicle_number',
                            ignoreRecord: true
                        )
                        ->helperText(
                            'Spaces and hyphens are removed automatically.'
                        ),

                    TextInput::make('chassis_number')
                        ->label('Chassis Number')
                        ->maxLength(100),

                    TextInput::make('engine_number')
                        ->label('Engine Number')
                        ->maxLength(100),

                    TextInput::make('insurance_number')
                        ->label('Insurance Number')
                        ->maxLength(100),

                    TextInput::make('owner_name')
                        ->label('Registered Owner Name')
                        ->required()
                        ->maxLength(255),

                    TextInput::make('insurance_company_name')
                        ->label('Insurance Company')
                        ->maxLength(255),
                ]),

            /*
            |--------------------------------------------------------------------------
            | General Vehicle Details
            |--------------------------------------------------------------------------
            */

            Section::make('Vehicle Details')
                ->compact()
                ->collapsible()
                ->description(
                    'Information shown to customers while selecting the vehicle.'
                )
                ->icon('heroicon-o-information-circle')
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 4,
                ])
                ->schema([
                    TextInput::make('car_company_name')
                        ->label('Brand')
                        ->placeholder(
                            fn (Forms\Get $get): string =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                                    ? 'Honda / TVS / Royal Enfield'
                                    : 'Maruti Suzuki'
                        )
                        ->required()
                        ->maxLength(100),

                    TextInput::make('model_name')
                        ->label('Model')
                        ->placeholder(
                            fn (Forms\Get $get): string =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                                    ? 'Activa 6G / Classic 350'
                                    : 'Swift Dzire'
                        )
                        ->required()
                        ->maxLength(100),

                    Select::make('car_classification')
                        ->label(
                            fn (Forms\Get $get): string =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                                    ? 'Body Classification'
                                    : 'Car Category'
                        )
                        ->options([
                            'hatchback' => 'Hatchback',
                            'sedan' => 'Sedan',
                            'suv' => 'SUV',
                            'muv' => 'MUV',
                            'luxury' => 'Luxury',
                            'van' => 'Van',
                            'commuter' => 'Commuter Bike',
                            'sports' => 'Sports Bike',
                            'cruiser' => 'Cruiser Bike',
                            'adventure' => 'Adventure Bike',
                            'scooter' => 'Scooter',
                            'electric' => 'Electric Two-Wheeler',
                            'other' => 'Other',
                        ])
                        ->searchable()
                        ->native(false),

                    TextInput::make('car_color')
                        ->label('Color')
                        ->maxLength(50),

                    TextInput::make('manufacture_year')
                        ->label('Manufacture Year')
                        ->numeric()
                        ->minValue(1990)
                        ->maxValue(
                            (int) now()->format('Y') + 1
                        ),

                    Select::make('fuel_type')
                        ->label('Fuel Type')
                        ->options([
                            'petrol' => 'Petrol',
                            'diesel' => 'Diesel',
                            'cng' => 'CNG',
                            'electric' => 'Electric',
                            'hybrid' => 'Hybrid',
                        ])
                        ->native(false)
                        ->searchable(),

                    Select::make('transmission')
                        ->label('Transmission')
                        ->options([
                            'manual' => 'Manual',
                            'automatic' => 'Automatic',
                            'amt' => 'AMT',
                            'cvt' => 'CVT',
                        ])
                        ->native(false)
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                $get('service_type')
                                    !== Vehicle::SERVICE_BIKE_RENTAL
                        ),

                    Select::make('gear_type')
                        ->label('Gear Type')
                        ->options(Vehicle::gearTypeOptions())
                        ->native(false)
                        ->required(
                            fn (Forms\Get $get): bool =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                        )
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                        ),

                    TextInput::make('seats')
                        ->label('Seats')
                        ->numeric()
                        ->minValue(1)
                        ->maxValue(20)
                        ->default(5),

                    TextInput::make('bags')
                        ->label('Luggage Bags')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(20)
                        ->default(2)
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                $get('service_type')
                                    !== Vehicle::SERVICE_BIKE_RENTAL
                        ),
                ]),

            /*
            |--------------------------------------------------------------------------
            | Bike Specifications
            |--------------------------------------------------------------------------
            */

            Section::make('Bike Specifications')
                ->compact()
                ->collapsible()
                ->collapsed()
                ->description(
                    'Technical specifications and helmet configuration for Bike Rental.'
                )
                ->icon('heroicon-o-wrench-screwdriver')
                ->visible(
                    fn (Forms\Get $get): bool =>
                        $get('service_type')
                            === Vehicle::SERVICE_BIKE_RENTAL
                )
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 4,
                ])
                ->schema([
                    TextInput::make('engine_cc')
                        ->label('Engine Capacity')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(3000)
                        ->suffix('CC')
                        ->required(
                            fn (Forms\Get $get): bool =>
                                $get('fuel_type') !== 'electric'
                        ),

                    TextInput::make('fuel_capacity')
                        ->label('Fuel Tank Capacity')
                        ->numeric()
                        ->minValue(0)
                        ->suffix('Litres')
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                $get('fuel_type') !== 'electric'
                        ),

                    TextInput::make('mileage')
                        ->label('Expected Mileage')
                        ->numeric()
                        ->minValue(0)
                        ->suffix('km/l'),

                    Toggle::make('helmet_available')
                        ->label('Helmet Available')
                        ->default(false)
                        ->live(),

                    TextInput::make('included_helmets')
                        ->label('Free Helmets Included')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(2)
                        ->default(0)
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                (bool) $get('helmet_available')
                        ),

                    TextInput::make('maximum_helmets')
                        ->label('Maximum Helmets')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(2)
                        ->default(2)
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                (bool) $get('helmet_available')
                        ),

                    TextInput::make('helmet_charge')
                        ->label('Extra Helmet Charge')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹')
                        ->default(100)
                        ->visible(
                            fn (Forms\Get $get): bool =>
                                (bool) $get('helmet_available')
                        )
                        ->helperText(
                            'Charge for each helmet above the included quantity.'
                        ),
                ]),

            /*
            |--------------------------------------------------------------------------
            | Rental Pricing
            |--------------------------------------------------------------------------
            */

            Section::make('Pricing')
                ->compact()
                ->collapsible()
                ->icon('heroicon-o-banknotes')
                ->visible(
                    fn (Forms\Get $get): bool =>
                        in_array(
                            $get('service_type'),
                            [
                                Vehicle::SERVICE_SELF_DRIVE,
                                Vehicle::SERVICE_BIKE_RENTAL,
                            ],
                            true
                        )
                )
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 4,
                ])
                ->schema([
                    Select::make('partner_payout_mode')
                        ->label('Vendor payout mode')
                        ->options(['percentage' => 'Percentage of rental', 'fixed' => 'Fixed per 24 hours', 'monthly' => 'Monthly fixed agreement'])
                        ->default('percentage')
                        ->afterStateHydrated(function (Select $component, mixed $state): void {
                            $component->state(Vehicle::normalizePartnerPayoutMode($state));
                        })
                        ->required(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && (auth()->user()?->canUseAdminLogin() ?? false))
                        ->rules(['in:percentage,fixed,monthly'])
                        ->selectablePlaceholder(false)
                        ->live()
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE)
                        ->disabled(fn (): bool => ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->dehydrated(fn (): bool => auth()->user()?->canUseAdminLogin() ?? false)
                        ->helperText('Admin sets the agreement once. Saved terms apply to new bookings; existing booking terms stay unchanged.'),
                    Forms\Components\DatePicker::make('partner_joining_date')
                        ->label('Car joining / attachment date')
                        ->displayFormat('d M Y')
                        ->format('Y-m-d')
                        ->default(fn (): string => \App\Services\VendorLifecycleClock::today()->toDateString())
                        ->required(fn (): bool => auth()->user()?->canUseAdminLogin() ?? false)
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE)
                        ->disabled(fn (): bool => ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->dehydrated(fn (): bool => auth()->user()?->canUseAdminLogin() ?? false)
                        ->live()
                        ->helperText('Actual joining date. Monthly cycles follow this day each calendar month; short months use their last day.'),
                    Placeholder::make('partner_monthly_cycle_preview')
                        ->label('Monthly cycle')
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && $get('partner_payout_mode') === 'monthly')
                        ->content(function (Forms\Get $get): string {
                            if (blank($get('partner_joining_date'))) {
                                return 'Select the actual joining date to see the monthly cycle.';
                            }
                            if (! in_array(config('vendor_lifecycle.billing_basis'), ['joining_date', 'fixed_day'], true)) {
                                return 'Joining date saved. Monthly billing rule is awaiting configuration.';
                            }
                            try {
                                $cycle = \App\Services\VendorMonthlySchedule::forBillingDate((string) $get('partner_joining_date'), (string) config('vendor_lifecycle.billing_basis'), (int) config('vendor_lifecycle.billing_day', 15));
                            } catch (\Illuminate\Validation\ValidationException $exception) {
                                return 'Select a valid joining date.';
                            }
                            $display = static fn (string $date): string => \Carbon\CarbonImmutable::parse($date)->format('d M Y');

                            return ($cycle['started'] ? 'Period: ' : 'Upcoming period: ') . $display($cycle['period_start']) . ' – ' . $display($cycle['period_end'])
                                . '. Next cycle: ' . $display($cycle['next_billing_date']) . '.';
                        }),
                    TextInput::make('partner_fixed_rate_per_24h')
                        ->label('Vendor amount per 24 hours')->prefix('₹')->numeric()
                        ->minValue(0.01)->maxValue(500000)->rules(['decimal:0,2'])
                        ->required(fn (Forms\Get $get): bool => $get('partner_payout_mode') === 'fixed' && (auth()->user()?->canUseAdminLogin() ?? false))
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && $get('partner_payout_mode') === 'fixed')
                        ->disabled(fn (): bool => ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->dehydrated(fn (): bool => auth()->user()?->canUseAdminLogin() ?? false)
                        ->helperText('Exact duration: ₹3,000 × 30 / 24 = ₹3,750. Independent of customer rent; security excluded.'),
                    TextInput::make('partner_monthly_amount')
                        ->label('Vendor monthly agreement amount')->prefix('₹')->numeric()
                        ->minValue(0.01)->maxValue(500000)->rules(['decimal:0,2'])
                        ->required(fn (Forms\Get $get): bool => $get('partner_payout_mode') === 'monthly' && (auth()->user()?->canUseAdminLogin() ?? false))
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && $get('partner_payout_mode') === 'monthly')
                        ->disabled(fn (): bool => ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->dehydrated(fn (): bool => auth()->user()?->canUseAdminLogin() ?? false)
                        ->helperText('Fixed monthly owner payment, independent of bookings. No booking-wise vendor payout. Admin records the monthly payment separately.'),
                    TextInput::make('hourly_price')
                        ->disabled(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && in_array($get('partner_payout_mode'), ['fixed', 'monthly'], true) && ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->label('Hourly Price')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹')
                        ->required()
                        ->live(debounce: 350)
                        ->afterStateUpdated(
                            function (
                                mixed $state,
                                Forms\Set $set
                            ): void {
                                $hourlyPrice = max(0, (float) $state);
                                $dailyPrice = round($hourlyPrice * 24, 2);

                                $set('daily_price', $dailyPrice);
                                $set(
                                    'weekly_price',
                                    round(($dailyPrice * 7) * 0.80, 2)
                                );
                                $set(
                                    'monthly_price',
                                    round(($dailyPrice * 30) * 0.70, 2)
                                );
                            }
                        ),

                    TextInput::make('daily_price')
                        ->disabled(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && in_array($get('partner_payout_mode'), ['fixed', 'monthly'], true) && ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->label('24-Hour Price')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹')
                        ->required()
                        ->live(debounce: 350)
                        ->afterStateUpdated(
                            function (
                                mixed $state,
                                Forms\Set $set
                            ): void {
                                $dailyPrice = max(0, (float) $state);

                                $set(
                                    'weekly_price',
                                    round(($dailyPrice * 7) * 0.80, 2)
                                );
                                $set(
                                    'monthly_price',
                                    round(($dailyPrice * 30) * 0.70, 2)
                                );
                            }
                        )
                        ->helperText('Customer price for a complete 24-hour rental.'),

                    TextInput::make('commission_percentage')
                        ->label('DuraCabs commission')
                        ->helperText('DuraCabs 70% means vendor 30%. Applied to rental only; refundable security is excluded.')
                        ->rules(['decimal:0,2'])
                        ->disabled(fn (): bool => ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->dehydrated(fn (): bool => auth()->user()?->canUseAdminLogin() ?? false)
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') !== Vehicle::SERVICE_SELF_DRIVE || ($get('partner_payout_mode') ?? 'percentage') === 'percentage')
                        ->numeric()
                        ->minValue(0)
                        ->maxValue(100)
                        ->suffix('%')
                        ->default(30)
                        ->required()
                        ->live(debounce: 300),

                    Placeholder::make('vendor_hourly_preview')
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') !== Vehicle::SERVICE_SELF_DRIVE || ($get('partner_payout_mode') ?? 'percentage') === 'percentage')
                        ->label('Vendor')
                        ->content(
                            function (Forms\Get $get): string {
                                $customer = max(0, (float) $get('hourly_price'));
                                $commission = min(
                                    100,
                                    max(0, (float) ($get('commission_percentage') ?? 30))
                                );

                                return '₹' . number_format(
                                    $customer * (1 - ($commission / 100)),
                                    2
                                );
                            }
                        ),

                    Placeholder::make('admin_hourly_preview')
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') !== Vehicle::SERVICE_SELF_DRIVE || ($get('partner_payout_mode') ?? 'percentage') === 'percentage')
                        ->label('Admin')
                        ->content(
                            function (Forms\Get $get): string {
                                $customer = max(0, (float) $get('hourly_price'));
                                $commission = min(
                                    100,
                                    max(0, (float) ($get('commission_percentage') ?? 30))
                                );

                                return '₹' . number_format(
                                    $customer * ($commission / 100),
                                    2
                                );
                            }
                        ),

                    Placeholder::make('compact_price_summary')
                        ->visible(fn (Forms\Get $get): bool => $get('service_type') !== Vehicle::SERVICE_SELF_DRIVE || ($get('partner_payout_mode') ?? 'percentage') === 'percentage')
                        ->label('')
                        ->columnSpanFull()
                        ->content(
                            function (Forms\Get $get): HtmlString {
                                $hourly = max(0, (float) $get('hourly_price'));
                                $commission = min(
                                    100,
                                    max(0, (float) ($get('commission_percentage') ?? 30))
                                );
                                $vendorFactor = 1 - ($commission / 100);

                                $daily = max(0, (float) $get('daily_price'));
                                $weekly = max(0, (float) $get('weekly_price'));
                                $monthly = max(0, (float) $get('monthly_price'));

                                $money = static fn (float $amount): string =>
                                    '₹' . number_format($amount, 0);

                                return new HtmlString(
                                    '<div class="grid grid-cols-3 gap-2 text-sm">'
                                    . '<div class="rounded-lg border border-gray-200 p-2 dark:border-gray-700">'
                                    . '<span class="font-medium">24H</span> '
                                    . '<span class="text-gray-500">C ' . $money($daily) . '</span> / '
                                    . '<span class="font-medium">V ' . $money($daily * $vendorFactor) . '</span>'
                                    . '</div>'
                                    . '<div class="rounded-lg border border-gray-200 p-2 dark:border-gray-700">'
                                    . '<span class="font-medium">7D</span> '
                                    . '<span class="text-gray-500">C ' . $money($weekly) . '</span> / '
                                    . '<span class="font-medium">V ' . $money($weekly * $vendorFactor) . '</span>'
                                    . '</div>'
                                    . '<div class="rounded-lg border border-gray-200 p-2 dark:border-gray-700">'
                                    . '<span class="font-medium">30D</span> '
                                    . '<span class="text-gray-500">C ' . $money($monthly) . '</span> / '
                                    . '<span class="font-medium">V ' . $money($monthly * $vendorFactor) . '</span>'
                                    . '</div>'
                                    . '</div>'
                                );
                            }
                        ),

                    TextInput::make('weekly_price')
                        ->disabled(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && in_array($get('partner_payout_mode'), ['fixed', 'monthly'], true) && ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->label('7-Day Price')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹'),

                    TextInput::make('monthly_price')
                        ->disabled(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && in_array($get('partner_payout_mode'), ['fixed', 'monthly'], true) && ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->label('30-Day Price')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹'),

                    TextInput::make('security_deposit')
                        ->disabled(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE && in_array($get('partner_payout_mode'), ['fixed', 'monthly'], true) && ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->label('Security Deposit')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹')
                        ->default(
                            fn (Forms\Get $get): int =>
                                $get('service_type')
                                    === Vehicle::SERVICE_BIKE_RENTAL
                                    ? 2000
                                    : 5000
                        )
                        ->required(),

                    TextInput::make('minimum_booking_hours')
                        ->label('Minimum Billable Hours')
                        ->helperText('Shorter bookings are allowed. Rental charges use at least these hours.')
                        ->numeric()
                        ->minValue(1)
                        ->default(24)
                        ->required(),

                    TextInput::make('free_km')
                        ->label('Included KM (24H)')
                        ->numeric()
                        ->minValue(0)
                        ->suffix('km')
                        ->default(300),

                    TextInput::make('extra_km_rate')
                        ->label('Extra KM')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹')
                        ->suffix('/km')
                        ->default(7),

                    TextInput::make('maximum_booking_hours')
                        ->label('Unlimited KM Add-on')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹')
                        ->default(1500)
                        ->helperText('0 = unlimited KM option unavailable.'),

                    TextInput::make('extra_hour_rate')
                        ->label('Late Return')
                        ->numeric()
                        ->minValue(0)
                        ->prefix('₹')
                        ->suffix('/hour')
                        ->default(300),
                ]),

            /*
            |--------------------------------------------------------------------------
            | Taxi Pricing Notice
            |--------------------------------------------------------------------------
            */

            Section::make('Taxi Pricing')
                ->compact()
                ->collapsible()
                ->collapsed()
                ->description(
                    'Taxi with driver fares are calculated by the backend route-pricing engine. Rental prices are not required here.'
                )
                ->icon('heroicon-o-information-circle')
                ->visible(
                    fn (Forms\Get $get): bool =>
                        $get('service_type')
                            === Vehicle::SERVICE_TAXI
                )
                ->schema([
                    Placeholder::make('taxi_pricing_information')
                        ->label('')
                        ->content(
                            new HtmlString(
                                '<div class="text-sm text-gray-600 dark:text-gray-300">
                                    Taxi fare will continue to use city, route,
                                    vehicle category, per-kilometre and package
                                    pricing configured in the existing taxi
                                    pricing system.
                                </div>'
                            )
                        ),
                ]),

            /*
            |--------------------------------------------------------------------------
            | Vehicle Photos
            |--------------------------------------------------------------------------
            */

            Section::make('Vehicle Photos')
                ->compact()
                ->collapsible()
                ->description(
                    'Add up to 10 clear vehicle photos. Front Photo is required for a new vehicle; all other photos are optional.'
                )
                ->icon('heroicon-o-photo')
                ->columns([
                    'default' => 1,
                    'md' => 2,
                    'xl' => 3,
                ])
                ->schema([
                    Placeholder::make('front_photo_preview')
                        ->label('Current Front Photo')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->front_image_url,
                                    media: $record?->frontMedia,
                                    legacyPath: $record?->front_image,
                                    alt: 'Front Photo',
                                    emptyText: 'No front photo available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('back_photo_preview')
                        ->label('Current Back Photo')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->back_image_url,
                                    media: $record?->backMedia,
                                    legacyPath: $record?->back_image,
                                    alt: 'Back Photo',
                                    emptyText: 'No back photo available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('left_side_photo_preview')
                        ->label('Current Left Side')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->left_side_image_url,
                                    media: $record?->leftSideMedia,
                                    legacyPath: $record?->left_side_image,
                                    alt: 'Left Side',
                                    emptyText: 'No left side available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('right_side_photo_preview')
                        ->label('Current Right Side')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->right_side_image_url,
                                    media: $record?->rightSideMedia,
                                    legacyPath: $record?->right_side_image,
                                    alt: 'Right Side',
                                    emptyText: 'No right side available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('front_left_photo_preview')
                        ->label('Current Front Left Angle')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->front_left_image_url,
                                    media: $record?->frontLeftMedia,
                                    legacyPath: $record?->front_left_image,
                                    alt: 'Front Left Angle',
                                    emptyText: 'No front left angle available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('front_right_photo_preview')
                        ->label('Current Front Right Angle')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->front_right_image_url,
                                    media: $record?->frontRightMedia,
                                    legacyPath: $record?->front_right_image,
                                    alt: 'Front Right Angle',
                                    emptyText: 'No front right angle available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('interior_photo_preview')
                        ->label('Current Interior / Dashboard')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->interior_image_url,
                                    media: $record?->interiorMedia,
                                    legacyPath: $record?->interior_image,
                                    alt: 'Interior / Dashboard',
                                    emptyText: 'No interior / dashboard available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('front_seats_photo_preview')
                        ->label('Current Front Seats')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->front_seats_image_url,
                                    media: $record?->frontSeatsMedia,
                                    legacyPath: $record?->front_seats_image,
                                    alt: 'Front Seats',
                                    emptyText: 'No front seats available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('rear_seats_photo_preview')
                        ->label('Current Rear Seats')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->rear_seats_image_url,
                                    media: $record?->rearSeatsMedia,
                                    legacyPath: $record?->rear_seats_image,
                                    alt: 'Rear Seats',
                                    emptyText: 'No rear seats available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('boot_photo_preview')
                        ->label('Current Boot / Luggage')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleImagePreview(
                                    url: $record?->boot_image_url,
                                    media: $record?->bootMedia,
                                    legacyPath: $record?->boot_image,
                                    alt: 'Boot / Luggage',
                                    emptyText: 'No boot / luggage available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    DuraImageUpload::vehicle(
                        name: 'front_upload',
                        module: 'vehicle-front',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Front Photo'
                                    : 'Front Photo'
                        )
                        ->required(
                            fn (string $operation): bool => $operation === 'create'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Required. Upload a clear front photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'back_upload',
                        module: 'vehicle-back',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Back Photo'
                                    : 'Back Photo'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'left_side_upload',
                        module: 'vehicle-left-side',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Left Side'
                                    : 'Left Side'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'right_side_upload',
                        module: 'vehicle-right-side',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Right Side'
                                    : 'Right Side'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'front_left_upload',
                        module: 'vehicle-front-left',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Front Left Angle'
                                    : 'Front Left Angle'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'front_right_upload',
                        module: 'vehicle-front-right',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Front Right Angle'
                                    : 'Front Right Angle'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'interior_upload',
                        module: 'vehicle-interior',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Interior / Dashboard'
                                    : 'Interior / Dashboard'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'front_seats_upload',
                        module: 'vehicle-front-seats',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Front Seats'
                                    : 'Front Seats'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'rear_seats_upload',
                        module: 'vehicle-rear-seats',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Rear Seats'
                                    : 'Rear Seats'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    DuraImageUpload::vehicle(
                        name: 'boot_upload',
                        module: 'vehicle-boot',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->extraAttributes(['class' => 'max-w-xs'])
                        ->label(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Replace Boot / Luggage'
                                    : 'Boot / Luggage'
                        )
                        ->helperText(
                            fn (string $operation): string =>
                                $operation === 'edit'
                                    ? 'Leave empty to keep the existing photo.'
                                    : 'Optional photo.'
                        ),

                    Hidden::make('front_media_id'),
                    Hidden::make('back_media_id'),
                    Hidden::make('left_side_media_id'),
                    Hidden::make('right_side_media_id'),
                    Hidden::make('front_left_media_id'),
                    Hidden::make('front_right_media_id'),
                    Hidden::make('interior_media_id'),
                    Hidden::make('front_seats_media_id'),
                    Hidden::make('rear_seats_media_id'),
                    Hidden::make('boot_media_id'),
                ]),

            /*
            |--------------------------------------------------------------------------
            | Documents
            |--------------------------------------------------------------------------
            */

            Section::make('Car validity and document renewals')
                ->visible(fn (Forms\Get $get): bool => $get('service_type') === Vehicle::SERVICE_SELF_DRIVE)
                ->columns(3)
                ->schema([
                    Forms\Components\DatePicker::make('first_registration_date')
                        ->label('RC first registration date')->format('Y-m-d')->displayFormat('d M Y')
                        ->required()->maxDate(\App\Services\VendorLifecycleClock::today())
                        ->minDate(fn (Forms\Get $get) => \App\Services\VendorLifecycleClock::date($get('partner_joining_date') ?: \App\Services\VendorLifecycleClock::today()->toDateString())->subYearsNoOverflow(3))
                        ->helperText('At attachment the car must be at most 3 years old.'),
                    Forms\Components\DatePicker::make('partner_agreement_expires_on')
                        ->label('Agreement expiry date')->format('Y-m-d')->displayFormat('d M Y')
                        ->minDate(fn (Forms\Get $get) => \App\Services\VendorLifecycleClock::date($get('partner_joining_date') ?: \App\Services\VendorLifecycleClock::today()->toDateString())->addDay())
                        ->maxDate(fn (Forms\Get $get) => \App\Services\VendorLifecycleClock::date($get('partner_joining_date') ?: \App\Services\VendorLifecycleClock::today()->toDateString())->addYearsNoOverflow(3))
                        ->dehydrateStateUsing(fn ($state, Forms\Get $get) => filled($state) ? $state : \App\Services\VendorLifecycleClock::date($get('partner_joining_date') ?: \App\Services\VendorLifecycleClock::today()->toDateString())->addYearsNoOverflow(3)->toDateString())
                        ->disabled(fn (): bool => ! (auth()->user()?->canUseAdminLogin() ?? false))
                        ->dehydrated(fn (): bool => auth()->user()?->canUseAdminLogin() ?? false)
                        ->helperText('Leave blank for joining + 3 years. For a 6-month agreement select joining + 6 months. Maximum 3 years; expires at the start of this date.'),
                    Placeholder::make('agreement_remaining')
                        ->label('Remaining attachment validity')
                        ->content(function (?Vehicle $record): string {
                            if (! $record?->partner_agreement_expires_on) return 'Expiry will be set when the joining date is saved.';
                            $days = (int) \App\Services\VendorLifecycleClock::today()->diffInDays(\App\Services\VendorLifecycleClock::date($record->partner_agreement_expires_on->toDateString()), false);
                            return $days <= 0 ? 'Validity expired' : $days . ' days';
                        }),
                    Forms\Components\DatePicker::make('rc_expiry_date')->label('RC validity end date')->format('Y-m-d')->displayFormat('d M Y'),
                    Forms\Components\DatePicker::make('puc_expiry_date')->label('PUC expiry')->format('Y-m-d')->displayFormat('d M Y'),
                    Forms\Components\DatePicker::make('insurance_expiry_date')->label('Insurance expiry')->format('Y-m-d')->displayFormat('d M Y'),
                    Forms\Components\DatePicker::make('gps_expiry_date')->label('GPS recharge validity end')->format('Y-m-d')->displayFormat('d M Y'),
                ]),

            Section::make('Vehicle Documents')
                ->compact()
                ->collapsible()
                ->description(
                    'View existing vehicle documents or upload a replacement. Leaving a replacement field empty keeps the current document.'
                )
                ->icon('heroicon-o-document-text')
                ->columns([
                    'default' => 1,
                    'lg' => 3,
                ])
                ->schema([
                    Placeholder::make('rc_document_preview')
                        ->label('Current RC Document')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleDocumentPreview(
                                    media: $record?->rcMedia,
                                    legacyPath: $record?->rc_image,
                                    title: 'RC Document',
                                    emptyText: 'No RC document available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('insurance_document_preview')
                        ->label('Current Insurance Document')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleDocumentPreview(
                                    media: $record?->insuranceMedia,
                                    legacyPath: $record?->insurance_image,
                                    title: 'Insurance Document',
                                    emptyText: 'No insurance document available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    Placeholder::make('pollution_document_preview')
                        ->label('Current PUC / Pollution Document')
                        ->content(
                            fn (?Vehicle $record): HtmlString =>
                                static::vehicleDocumentPreview(
                                    media: $record?->pollutionMedia,
                                    legacyPath: $record?->polution_image,
                                    title: 'PUC / Pollution Document',
                                    emptyText: 'No PUC / pollution document available',
                                )
                        )
                        ->visible(fn (?Vehicle $record): bool => $record instanceof Vehicle),

                    DuraImageUpload::document(
                        name: 'rc_upload',
                        module: 'vehicle-rc',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->label(fn (string $operation): string =>
                            $operation === 'edit' ? 'Replace RC Document' : 'RC Document')
                        ->helperText(fn (string $operation): string =>
                            $operation === 'edit'
                                ? 'Leave empty to keep the existing RC document.'
                                : 'Upload the RC document.')
                        ->required(fn (string $operation): bool => $operation === 'create'),

                    DuraImageUpload::document(
                        name: 'insurance_upload',
                        module: 'vehicle-insurance',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->label(fn (string $operation): string =>
                            $operation === 'edit' ? 'Replace Insurance Document' : 'Insurance Document')
                        ->helperText(fn (string $operation): string =>
                            $operation === 'edit'
                                ? 'Leave empty to keep the existing insurance document.'
                                : 'Upload the insurance document.')
                        ->required(fn (string $operation): bool => $operation === 'create'),

                    DuraImageUpload::document(
                        name: 'pollution_upload',
                        module: 'vehicle-puc',
                    )
                        ->panelLayout('compact')
                        ->imagePreviewHeight('56')
                        ->panelAspectRatio('5:1')
                        ->columnSpan(1)
                        ->label(fn (string $operation): string =>
                            $operation === 'edit'
                                ? 'Replace PUC / Pollution Document'
                                : 'PUC / Pollution Document')
                        ->helperText(fn (string $operation): string =>
                            $operation === 'edit'
                                ? 'Leave empty to keep the existing PUC / pollution document.'
                                : 'Upload the PUC / pollution document.'),

                    Hidden::make('rc_media_id'),
                    Hidden::make('insurance_media_id'),
                    Hidden::make('pollution_media_id'),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\ImageColumn::make(
                    'front_image_url'
                )
                    ->label('Vehicle')
                    ->square()
                    ->size(70)
                    ->defaultImageUrl(
                        asset('images/no-image.png')
                    ),

                Tables\Columns\TextColumn::make(
                    'vehicle_number'
                )
                    ->label('Registration')
                    ->searchable()
                    ->sortable()
                    ->copyable()
                    ->weight('bold'),

                Tables\Columns\TextColumn::make(
                    'display_name'
                )
                    ->label('Vehicle')
                    ->searchable([
                        'car_company_name',
                        'model_name',
                    ]),

                Tables\Columns\TextColumn::make(
                    'service_type'
                )
                    ->label('Service')
                    ->badge()
                    ->formatStateUsing(
                        fn (?string $state): string =>
                            Vehicle::serviceTypeOptions()[$state]
                            ?? ucfirst(
                                str_replace(
                                    '_',
                                    ' ',
                                    (string) $state
                                )
                            )
                    )
                    ->color(
                        fn (?string $state): string =>
                            match ($state) {
                                Vehicle::SERVICE_TAXI => 'info',
                                Vehicle::SERVICE_BIKE_RENTAL => 'warning',
                                default => 'success',
                            }
                    )
                    ->sortable(),

                Tables\Columns\TextColumn::make(
                    'vehicle_type'
                )
                    ->label('Type')
                    ->badge()
                    ->formatStateUsing(
                        fn (?string $state): string =>
                            Vehicle::vehicleTypeOptions()[$state]
                            ?? ucfirst((string) $state)
                    )
                    ->toggleable(),

                Tables\Columns\TextColumn::make(
                    'transporter.user.name'
                )
                    ->label('Transporter')
                    ->placeholder('Not assigned')
                    ->searchable()
                    ->toggleable(),

                Tables\Columns\TextColumn::make(
                    'car_classification'
                )
                    ->label('Category')
                    ->badge()
                    ->formatStateUsing(
                        fn (?string $state): string =>
                            filled($state)
                                ? ucfirst(
                                    str_replace(
                                        '_',
                                        ' ',
                                        $state
                                    )
                                )
                                : 'Not set'
                    )
                    ->toggleable(),

                Tables\Columns\TextColumn::make(
                    'daily_price'
                )
                    ->label('24-Hour Price')
                    ->money('INR')
                    ->sortable(),

                Tables\Columns\TextColumn::make(
                    'commission_percentage'
                )
                    ->label('Commission')
                    ->suffix('%')
                    ->placeholder('30%')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                Tables\Columns\TextColumn::make(
                    'security_deposit'
                )
                    ->label('Security')
                    ->money('INR')
                    ->sortable()
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),

                Tables\Columns\TextColumn::make(
                    'verification_status'
                )
                    ->label('Approval')
                    ->badge()
                    ->color(
                        fn (?string $state): string =>
                            match ($state) {
                                Vehicle::STATUS_APPROVED => 'success',
                                Vehicle::STATUS_REJECTED => 'danger',
                                default => 'warning',
                            }
                    )
                    ->formatStateUsing(
                        fn (?string $state): string =>
                            ucfirst((string) $state)
                    ),

                Tables\Columns\IconColumn::make('is_verified')
                    ->label('Verified')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\IconColumn::make('is_live')
                    ->label('Live')
                    ->boolean()
                    ->toggleable(),

                Tables\Columns\IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),

                Tables\Columns\TextColumn::make('created_at')
                    ->label('Created')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(
                        isToggledHiddenByDefault: true
                    ),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make(
                    'service_type'
                )
                    ->label('Service')
                    ->options(
                        Vehicle::serviceTypeOptions()
                    ),

                Tables\Filters\SelectFilter::make(
                    'vehicle_type'
                )
                    ->label('Vehicle Type')
                    ->options(
                        Vehicle::vehicleTypeOptions()
                    ),

                Tables\Filters\SelectFilter::make(
                    'verification_status'
                )
                    ->label('Approval Status')
                    ->options(
                        Vehicle::verificationStatusOptions()
                    ),

                Tables\Filters\SelectFilter::make(
                    'fuel_type'
                )
                    ->options([
                        'petrol' => 'Petrol',
                        'diesel' => 'Diesel',
                        'cng' => 'CNG',
                        'electric' => 'Electric',
                        'hybrid' => 'Hybrid',
                    ]),

                Tables\Filters\TernaryFilter::make('is_live')
                    ->label('Live for Booking'),

                Tables\Filters\TernaryFilter::make('is_verified')
                    ->label('Documents Verified'),

                Tables\Filters\TernaryFilter::make('is_active')
                    ->label('Active'),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),

                Tables\Actions\EditAction::make(),

                Tables\Actions\DeleteAction::make()
                    ->visible(
                        fn (Vehicle $record): bool =>
                            ! static::isPartnerPanel()
                            || $record->verification_status
                                !== Vehicle::STATUS_APPROVED
                    ),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    Tables\Actions\DeleteBulkAction::make()
                        ->visible(
                            fn (): bool =>
                                ! static::isPartnerPanel()
                        ),
                ]),
            ]);
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVehicles::route('/'),

            'create' => Pages\CreateVehicle::route(
                '/create'
            ),

            'edit' => Pages\EditVehicle::route(
                '/{record}/edit'
            ),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()
            ->with([
                'user',
                'transporter',
                'frontMedia',
                'backMedia',
                'leftSideMedia',
                'rightSideMedia',
                'frontLeftMedia',
                'frontRightMedia',
                'interiorMedia',
                'frontSeatsMedia',
                'rearSeatsMedia',
                'bootMedia',
                'rcMedia',
                'insuranceMedia',
                'pollutionMedia',
            ]);

        if (static::$fleetServiceType !== null) {
            // Scope the resource itself, including direct edit record lookup.
            // A table filter cannot expose a different fleet through this URL.
            $query->where('service_type', static::$fleetServiceType);
        }

        if (! static::isPartnerPanel()) {
            return $query;
        }

        $profileId = static::getCurrentPartnerProfileId();

        return $query->where(
            function (Builder $builder) use (
                $profileId
            ): void {
                $builder->where(
                    'user_id',
                    auth()->id()
                );

                if ($profileId !== null) {
                    $builder->orWhere(
                        'transporter_profile_id',
                        $profileId
                    );
                }
            }
        );
    }

    public static function isPartnerPanel(): bool
    {
        $user = auth()->user();

        if ($user === null) {
            return false;
        }

        if (
            method_exists($user, 'hasAnyRole')
            && $user->hasAnyRole([
                'Admin',
                'admin',
                'Super Admin',
                'super_admin',
                'super-admin',
            ])
        ) {
            return false;
        }

        if (method_exists($user, 'hasAnyRole')) {
            return $user->hasAnyRole([
                'Transporter',
                'transporter',
                'Vendor',
                'vendor',
                'Partner',
                'partner',
            ]);
        }

        return true;
    }

    public static function getCurrentPartnerProfileId(): ?int
    {
        $userId = auth()->id();

        if ($userId === null) {
            return null;
        }

        $profileId = TransporterProfile::query()
            ->where('user_id', $userId)
            ->value('id');

        return $profileId !== null
            ? (int) $profileId
            : null;
    }

    private static function vehicleDocumentPreview(
        ?AppMedia $media,
        ?string $legacyPath,
        string $title,
        string $emptyText,
    ): HtmlString {
        $viewUrl = null;
        $downloadUrl = null;
        $previewUrl = null;
        $fileName = null;

        if ($media instanceof AppMedia) {
            // Vehicle documents are private. Always render them through the
            // authenticated admin routes instead of exposing the stored path.
            $viewUrl = route('admin.media-files.show', ['media' => $media->getKey()]);
            $downloadUrl = route('admin.media-files.show', ['media' => $media->getKey(), 'download' => 1]);
            $previewUrl = $viewUrl;
            $fileName = $media->original_name ?: $media->name;
        } elseif (filled($legacyPath)) {
            // Old records may still contain a public legacy image path.
            $previewUrl = \App\Support\DuraImage::url((string) $legacyPath);
            $viewUrl = $previewUrl;
            $downloadUrl = $previewUrl;
        }

        if (blank($viewUrl)) {
            $safeEmptyText = e($emptyText);

            return new HtmlString(
                <<<HTML
                <div style="min-height:120px;display:flex;align-items:center;justify-content:center;padding:18px;border:1px dashed #d1d5db;border-radius:12px;background:#f9fafb;color:#6b7280;text-align:center;">
                    {$safeEmptyText}
                </div>
                HTML
            );
        }

        $safeViewUrl = e((string) $viewUrl);
        $safeDownloadUrl = e((string) $downloadUrl);
        $safePreviewUrl = e((string) $previewUrl);
        $safeTitle = e($title);
        $safeFileName = e((string) ($fileName ?: $title));

        $isImage = $media instanceof AppMedia
            ? \App\Support\MediaFormats::browserImage($media->mime_type)
            : (bool) preg_match('/\.(jpe?g|png|gif|webp)(\?.*)?$/i', (string) $previewUrl);

        $preview = $isImage
            ? <<<HTML
                <a href="{$safeViewUrl}" target="_blank" rel="noopener noreferrer" style="display:block;height:150px;border-radius:10px;overflow:hidden;background:#f3f4f6;">
                    <img src="{$safePreviewUrl}" alt="{$safeTitle}" style="display:block;width:100%;height:100%;object-fit:contain;">
                </a>
              HTML
            : <<<HTML
                <div style="min-height:110px;display:flex;align-items:center;justify-content:center;border-radius:10px;background:#f3f4f6;color:#374151;font-weight:700;text-align:center;padding:16px;">
                    {$safeFileName}
                </div>
              HTML;

        return new HtmlString(
            <<<HTML
            <div style="border:1px solid #e5e7eb;border-radius:12px;padding:10px;background:#fff;">
                {$preview}
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;">
                    <a href="{$safeViewUrl}" target="_blank" rel="noopener noreferrer" style="display:inline-flex;align-items:center;justify-content:center;padding:8px 12px;border-radius:8px;background:#2563eb;color:#fff;font-weight:700;text-decoration:none;">
                        View Document
                    </a>
                    <a href="{$safeDownloadUrl}" style="display:inline-flex;align-items:center;justify-content:center;padding:8px 12px;border-radius:8px;border:1px solid #d1d5db;color:#111827;font-weight:700;text-decoration:none;background:#fff;">
                        Download
                    </a>
                </div>
            </div>
            HTML
        );
    }

    private static function vehicleImagePreview(
        ?string $url,
        ?AppMedia $media,
        ?string $legacyPath,
        string $alt,
        string $emptyText,
    ): HtmlString {
        // Prefer the model accessor, then AppMedia, then the legacy DB path.
        // This keeps both car and bike records working regardless of whether
        // they were uploaded before or after the AppMedia migration.
        if ($media instanceof AppMedia) {
            $url = route('admin.media-files.show', ['media' => $media->getKey()]);
            if (!\App\Support\MediaFormats::browserImage($media->mime_type)) {
                return self::vehicleDocumentPreview($media, $legacyPath, $alt, $emptyText);
            }
        }

        if (blank($url) && filled($legacyPath)) {
            $url = \App\Support\DuraImage::url((string) $legacyPath);
        }

        if (blank($url)) {
            $safeEmptyText = e($emptyText);

            return new HtmlString(
                <<<HTML
                <div style="min-height:120px;display:flex;align-items:center;justify-content:center;padding:18px;border:1px dashed #d1d5db;border-radius:12px;background:#f9fafb;color:#6b7280;text-align:center;">
                    {$safeEmptyText}
                </div>
                HTML
            );
        }

        $safeUrl = e((string) $url);
        $safeAlt = e($alt);

        return new HtmlString(
            <<<HTML
            <div style="border:1px solid #e5e7eb;border-radius:12px;padding:10px;background:#fff;">
                <a href="{$safeUrl}" target="_blank" rel="noopener noreferrer" style="display:block;height:150px;border-radius:10px;overflow:hidden;background:#f3f4f6;">
                    <img src="{$safeUrl}" alt="{$safeAlt}" style="display:block;width:100%;height:100%;object-fit:contain;">
                </a>
                <div style="display:flex;flex-wrap:wrap;gap:8px;margin-top:10px;">
                    <a href="{$safeUrl}" target="_blank" rel="noopener noreferrer" style="display:inline-flex;align-items:center;justify-content:center;padding:8px 12px;border-radius:8px;background:#2563eb;color:#fff;font-weight:700;text-decoration:none;">
                        View Photo
                    </a>
                    <a href="{$safeUrl}" download style="display:inline-flex;align-items:center;justify-content:center;padding:8px 12px;border-radius:8px;border:1px solid #d1d5db;color:#111827;font-weight:700;text-decoration:none;background:#fff;">
                        Download
                    </a>
                </div>
            </div>
            HTML
        );
    }
}
