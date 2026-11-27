<?php

namespace App\Filament\Resources;

use App\Filament\Resources\SelfDriveBookingResource\Pages;
use App\Models\FleetManagement\TransporterProfile;
use App\Models\SelfDriveBooking;
use App\Models\User;
use App\Models\Vehicle;
use App\Services\RazorpayService;
use App\Services\SelfDriveSecurityRefundService;
use App\Services\WhatsAppService;
use Carbon\Carbon;
use Filament\Facades\Filament;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Forms\Get;
use Filament\Forms\Set;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SelfDriveBookingResource extends Resource
{
    protected static ?string $model = SelfDriveBooking::class;
    protected static ?string $navigationIcon = 'heroicon-o-calendar-days';
    protected static ?string $navigationGroup = null;
    protected static ?string $navigationLabel = 'Self Drive Bookings';
    protected static ?int $navigationSort = 4;

    public static function isTransporterPanel(): bool
    {
        return Filament::getCurrentPanel()?->getId() === 'transporter';
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery()->with([
            'customer', 'vehicle', 'transporter', 'staffCreation.staff',
            'transporter.user', 'vehicle.transporter.user', 'vehicle.user',
        ]);

        if (! static::isTransporterPanel()) {
            return $query;
        }

        $user = auth()->user();

        if (! $user) {
            return $query->whereRaw('1 = 0');
        }

        $profile = TransporterProfile::query()
            ->where('user_id', $user->id)
            ->when(
                filled($user->mobile),
                fn (Builder $q) => $q->orWhere('mobile', $user->mobile)
            )
            ->first();

        return $profile
            ? $query->where('transporter_profile_id', $profile->id)
            : $query->whereRaw('1 = 0');
    }

    public static function canCreate(): bool
    {
        return ! static::isTransporterPanel();
    }

    public static function canEdit(Model $record): bool
    {
        return ! static::isTransporterPanel();
    }

    public static function canDelete(Model $record): bool
    {
        return ! static::isTransporterPanel() && auth()->user()?->isAdmin() === true;
    }

    public static function canDeleteAny(): bool
    {
        return ! static::isTransporterPanel() && auth()->user()?->isAdmin() === true;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Booking Details')
                ->description('Customer, rental date/time and only cars available for the selected period.')
                ->schema([
                    Forms\Components\TextInput::make('booking_no')
                        ->label('Booking No')
                        ->readOnly()
                        ->dehydrated(false)
                        ->visible(fn (?SelfDriveBooking $record): bool =>
                            (bool) $record?->exists),

                    Forms\Components\Select::make('customer_id')
                        ->label('Customer')
                        ->relationship('customer', 'name')
                        ->getOptionLabelFromRecordUsing(
                            fn (User $record): string =>
                                ($record->name ?: 'No Name') . ' | ' .
                                ($record->mobile ?: 'No Mobile')
                        )
                        ->searchable(['name', 'mobile'])
                        ->preload()
                        ->required()
                        ->createOptionForm([
                            Forms\Components\TextInput::make('name')
                                ->label('Customer Name')
                                ->required()
                                ->maxLength(150),

                            Forms\Components\TextInput::make('mobile')
                                ->label('Mobile Number')
                                ->tel()
                                ->required()
                                ->maxLength(15),

                            Forms\Components\TextInput::make('email')
                                ->label('Email (Optional)')
                                ->email()
                                ->maxLength(255)
                                ->helperText('Blank chhodne par system automatic internal email generate karega.'),
                        ])
                        ->createOptionUsing(function (array $data): int {
                            $mobile = preg_replace('/\D+/', '', (string) ($data['mobile'] ?? ''));

                            if ($mobile === '') {
                                throw ValidationException::withMessages([
                                    'mobile' => 'Valid mobile number required hai.',
                                ]);
                            }

                            $existingUser = User::query()
                                ->where('mobile', $mobile)
                                ->first();

                            if ($existingUser) {
                                return (int) $existingUser->id;
                            }

                            $email = filled($data['email'] ?? null)
                                ? strtolower(trim((string) $data['email']))
                                : $mobile . '@customer.duracabs.local';

                            if (User::query()->where('email', $email)->exists()) {
                                $email = $mobile . '+' . Str::lower(Str::random(6))
                                    . '@customer.duracabs.local';
                            }

                            return (int) User::query()->create([
                                'name' => trim((string) ($data['name'] ?? 'Customer')),
                                'mobile' => $mobile,
                                'email' => $email,
                                'password' => bcrypt(Str::random(24)),
                            ])->id;
                        }),

                    Forms\Components\DatePicker::make('start_date')
                        ->label('Start Date')
                        ->required()
                        ->native(false)
                        ->live()
                        ->dehydrated(false)
                        ->afterStateHydrated(function (Set $set, ?SelfDriveBooking $record): void {
                            if ($record?->start_datetime) {
                                $set('start_date', $record->start_datetime->format('Y-m-d'));
                            }
                        })
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::syncRentalDateTime($get, $set)),

                    Forms\Components\TimePicker::make('start_time')
                        ->label('Start Time')
                        ->seconds(false)
                        ->required()
                        ->native()
                        ->displayFormat('h:i A')
                        ->format('H:i')
                        ->suffixIcon('heroicon-m-clock')
                        ->live()
                        ->dehydrated(false)
                        ->afterStateHydrated(function (Set $set, ?SelfDriveBooking $record): void {
                            if ($record?->start_datetime) {
                                $set('start_time', $record->start_datetime->format('H:i'));
                            }
                        })
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::syncRentalDateTime($get, $set)),

                    Forms\Components\DatePicker::make('end_date')
                        ->label('End Date')
                        ->required()
                        ->native(false)
                        ->live()
                        ->dehydrated(false)
                        ->afterStateHydrated(function (Set $set, ?SelfDriveBooking $record): void {
                            if ($record?->end_datetime) {
                                $set('end_date', $record->end_datetime->format('Y-m-d'));
                            }
                        })
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::syncRentalDateTime($get, $set)),

                    Forms\Components\TimePicker::make('end_time')
                        ->label('End Time')
                        ->seconds(false)
                        ->required()
                        ->native()
                        ->displayFormat('h:i A')
                        ->format('H:i')
                        ->suffixIcon('heroicon-m-clock')
                        ->live()
                        ->dehydrated(false)
                        ->afterStateHydrated(function (Set $set, ?SelfDriveBooking $record): void {
                            if ($record?->end_datetime) {
                                $set('end_time', $record->end_datetime->format('H:i'));
                            }
                        })
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::syncRentalDateTime($get, $set)),

                    Forms\Components\Select::make('vehicle_id')
                        ->label('Available Car')
                        ->options(function (Get $get, ?SelfDriveBooking $record): array {
                            $start = static::buildDateTime(
                                $get('start_date'),
                                $get('start_time')
                            );
                            $end = static::buildDateTime(
                                $get('end_date'),
                                $get('end_time')
                            );

                            if (! $start || ! $end || $end->lte($start)) {
                                return [];
                            }

                            return Vehicle::query()
                                ->with('transporter')
                                ->where('is_active', true)
                                ->availableForRentalPeriod($start, $end, $record?->getKey())
                                ->orderBy('car_company_name')
                                ->orderBy('model_name')
                                ->get()
                                ->mapWithKeys(function (Vehicle $vehicle): array {
                                    $name = trim(
                                        ($vehicle->car_company_name ?? '') . ' ' .
                                        ($vehicle->model_name ?? '')
                                    );
                                    $number = $vehicle->vehicle_number ?: 'No Number';
                                    $daily = (float) ($vehicle->daily_price ?? 0);
                                    $hourly = (float) ($vehicle->hourly_price ?? 0);

                                    $rate = $daily > 0
                                        ? '₹' . number_format($daily, 0) . '/day'
                                        : '₹' . number_format($hourly, 0) . '/hour';

                                    return [
                                        $vehicle->id =>
                                            "{$name} | {$number} | {$rate}"
                                    ];
                                })
                                ->all();
                        })
                        ->searchable()
                        ->preload()
                        ->required()
                        ->live()
                        ->helperText('Start and end date/time select karne ke baad sirf available cars dikhengi.')
                        ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                            $vehicle = Vehicle::query()->find($state);

                            if (! $vehicle) {
                                $set('transporter_profile_id', null);
                                $set('hourly_price', 0);
                                $set('price_per_day', 0);
                                $set('security_deposit', 0);
                                static::recalculateBooking($get, $set);
                                return;
                            }

                            $set('transporter_profile_id', $vehicle->transporter_profile_id);
                            $set('hourly_price', (float) ($vehicle->hourly_price ?? 0));
                            $set('price_per_day', (float) ($vehicle->daily_price ?? 0));
                            $set('security_deposit', (float) ($vehicle->security_deposit ?? 0));
                            $set(
                                'minimum_booking_hours',
                                max(1, (int) ($vehicle->minimum_booking_hours ?? 1))
                            );
                            $set('extra_hour_rate', (float) ($vehicle->extra_hour_rate ?? 0));
                            $set('extra_km_rate', (float) ($vehicle->extra_km_rate ?? 0));

                            static::recalculateBooking($get, $set);
                        }),

                    Forms\Components\Hidden::make('start_datetime'),
                    Forms\Components\Hidden::make('end_datetime'),
                    Forms\Components\Hidden::make('transporter_profile_id'),
                    Forms\Components\Hidden::make('minimum_booking_hours'),
                    Forms\Components\Hidden::make('extra_hour_rate'),
                    Forms\Components\Hidden::make('extra_km_rate'),

                    Forms\Components\TextInput::make('booked_hours')
                        ->label('Total Hours')
                        ->numeric()
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('total_days')
                        ->label('Total Days')
                        ->numeric()
                        ->readOnly()
                        ->dehydrated(),
                ])
                ->columns(4),

            Forms\Components\Section::make('Delivery / Pickup Service')
                ->description('Optional. Enable only when customer wants doorstep delivery or return pickup.')
                ->schema([
                    Forms\Components\Toggle::make('delivery_required')
                        ->label('Customer wants Delivery')
                        ->live()
                        ->dehydrated(false)
                        ->afterStateHydrated(function (Set $set, ?SelfDriveBooking $record): void {
                            $set(
                                'delivery_required',
                                filled($record?->delivery_address)
                                || (float) ($record?->delivery_price ?? 0) > 0
                            );
                        })
                        ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                            if (! $state) {
                                $set('delivery_address', null);
                                $set('delivery_price', 0);
                            }
                            static::recalculateBooking($get, $set);
                        }),

                    Forms\Components\Textarea::make('delivery_address')
                        ->label('Delivery Address')
                        ->rows(2)
                        ->visible(fn (Get $get): bool =>
                            (bool) $get('delivery_required'))
                        ->required(fn (Get $get): bool =>
                            (bool) $get('delivery_required'))
                        ->columnSpan(2),

                    Forms\Components\TextInput::make('delivery_price')
                        ->label('Delivery Price')
                        ->numeric()
                        ->prefix('₹')
                        ->default(0)
                        ->minValue(0)
                        ->live()
                        ->visible(fn (Get $get): bool =>
                            (bool) $get('delivery_required'))
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::recalculateBooking($get, $set)),

                    Forms\Components\Toggle::make('pickup_required')
                        ->label('Customer wants Return Pickup')
                        ->live()
                        ->dehydrated(false)
                        ->afterStateHydrated(function (Set $set, ?SelfDriveBooking $record): void {
                            $set(
                                'pickup_required',
                                filled($record?->pickup_address)
                                || (float) ($record?->pickup_price ?? 0) > 0
                            );
                        })
                        ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                            if (! $state) {
                                $set('pickup_address', null);
                                $set('pickup_price', 0);
                            }
                            static::recalculateBooking($get, $set);
                        }),

                    Forms\Components\Textarea::make('pickup_address')
                        ->label('Return Pickup Address')
                        ->rows(2)
                        ->visible(fn (Get $get): bool =>
                            (bool) $get('pickup_required'))
                        ->required(fn (Get $get): bool =>
                            (bool) $get('pickup_required'))
                        ->columnSpan(2),

                    Forms\Components\TextInput::make('pickup_price')
                        ->label('Pickup Price')
                        ->numeric()
                        ->prefix('₹')
                        ->default(0)
                        ->minValue(0)
                        ->live()
                        ->visible(fn (Get $get): bool =>
                            (bool) $get('pickup_required'))
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::recalculateBooking($get, $set)),
                ])
                ->columns(4),

            Forms\Components\Section::make('Price & GST')
                ->description('Automatic DB fare and Manual Price are GST-inclusive. Security Deposit is refundable and collected separately.')
                ->schema([
                    Forms\Components\TextInput::make('hourly_price')
                        ->label('Hourly DB Rate')
                        ->numeric()
                        ->prefix('₹')
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('price_per_day')
                        ->label('Daily DB Rate')
                        ->numeric()
                        ->prefix('₹')
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('total_amount')
                        ->label('Price as per Database')
                        ->numeric()
                        ->prefix('₹')
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('gst_percent')
                        ->label('GST')
                        ->numeric()
                        ->suffix('%')
                        ->default(18)
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('gst_amount')
                        ->label('GST Amount')
                        ->numeric()
                        ->prefix('₹')
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('discount_amount')
                        ->label('Discount')
                        ->numeric()
                        ->prefix('₹')
                        ->default(0)
                        ->minValue(0)
                        ->live()
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::recalculateBooking($get, $set)),

                    Forms\Components\TextInput::make('final_amount')
                        ->label('Grand Total')
                        ->numeric()
                        ->prefix('₹')
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('security_deposit')
                        ->label('Security Deposit (Refundable)')
                        ->numeric()
                        ->prefix('₹')
                        ->default(0)
                        ->minValue(0)
                        ->helperText('Fare/GST se separate refundable amount.'),

                    Forms\Components\TextInput::make('manual_price')
                        ->label('Manual Price (Optional)')
                        ->numeric()
                        ->prefix('₹')
                        ->minValue(0)
                        ->live()
                        ->helperText('Entered amount is treated as GST-inclusive final fare. Leave blank for automatic price.')
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::recalculateBooking($get, $set)),
                ])
                ->columns(3),

            Forms\Components\Section::make('Payment')
                ->schema([
                    Forms\Components\Select::make('payment_type')
                        ->label('Payment Type')
                        ->options([
                            'advance' => '₹500 Advance',
                            'full' => 'Full Payment',
                            'custom' => 'Custom Received Amount',
                        ])
                        ->required()
                        ->default('advance')
                        ->native(false)
                        ->live()
                        ->afterStateUpdated(function ($state, Set $set, Get $get): void {
                            if ($state !== 'custom') {
                                $set('paid_amount', 0);
                            }
                            static::syncPaymentFields($get, $set);
                        }),

                    Forms\Components\TextInput::make('paid_amount')
                        ->label('Custom Received Amount')
                        ->numeric()
                        ->prefix('₹')
                        ->minValue(0)
                        ->default(0)
                        ->live()
                        ->visible(fn (Get $get): bool =>
                            $get('payment_type') === 'custom')
                        ->afterStateUpdated(fn (Get $get, Set $set) =>
                            static::syncPaymentFields($get, $set)),

                    Forms\Components\Select::make('payment_method')
                        ->label('Payment Method')
                        ->options(static::paymentMethods())
                        ->required()
                        ->default('cash')
                        ->native(false),

                    Forms\Components\TextInput::make('payment_reference')
                        ->label('Payment Reference')
                        ->placeholder('Optional'),

                    Forms\Components\TextInput::make('advance_amount')
                        ->label('Advance')
                        ->numeric()
                        ->prefix('₹')
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\TextInput::make('remaining_amount')
                        ->label('Balance')
                        ->numeric()
                        ->prefix('₹')
                        ->readOnly()
                        ->dehydrated(),

                    Forms\Components\Select::make('payment_status')
                        ->label('Payment Status')
                        ->options(static::paymentStatuses())
                        ->disabled()
                        ->dehydrated()
                        ->native(false),
                ])
                ->columns(4),

            Forms\Components\Section::make('Booking Status')
                ->schema([
                    Forms\Components\Select::make('status')
                        ->label('Booking Status')
                        ->options(static::statusOptions())
                        ->required()
                        ->default(SelfDriveBooking::STATUS_CONFIRMED)
                        ->native(false),

                    Forms\Components\Hidden::make('booking_status')
                        ->default('confirmed'),

                    Forms\Components\Hidden::make('vendor_confirmation_status')
                        ->default('confirmed'),

                    Forms\Components\Hidden::make('document_status')
                        ->default('not_uploaded'),

                    Forms\Components\Hidden::make('settlement_status')
                        ->default(SelfDriveBooking::SETTLEMENT_PENDING),
                ])
                ->columns(2),

            Forms\Components\Section::make('Vehicle Inspection Photos')
                ->description('Vendor-uploaded pickup (start) and return (end) photos for this booking. Read-only.')
                ->schema([
                    Forms\Components\ViewField::make('vehicle_inspection_gallery')
                        ->label('')
                        ->view('filament.forms.components.self-drive-inspection-photos')
                        ->dehydrated(false)
                        ->columnSpanFull(),
                ])
                ->visible(fn (?SelfDriveBooking $record): bool => (bool) $record?->exists)
                ->columnSpanFull(),

            Forms\Components\Section::make('Customer Live Tracking')
                ->description('Live customer/device location while the Self Drive trip is running.')
                ->schema([
                    Forms\Components\ViewField::make('customer_live_tracking')
                        ->label('')
                        ->view('filament.forms.components.self-drive-live-tracking')
                        ->dehydrated(false)
                        ->columnSpanFull(),
                ])
                ->visible(fn (?SelfDriveBooking $record): bool =>
                    (bool) $record?->exists)
                ->columnSpanFull(),

            /*
             * Operational fields stay available only after a booking exists.
             * They are intentionally hidden from the simple Create Booking form.
             */
            Forms\Components\Section::make('Trip, KM & Final Charges')
                ->schema([
                    Forms\Components\TextInput::make('start_km')->numeric(),
                    Forms\Components\TextInput::make('end_km')->numeric(),
                    Forms\Components\TextInput::make('free_km')->numeric()->default(0),
                    Forms\Components\TextInput::make('extra_hour_rate')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('extra_km_rate')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('extra_hour_amount')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('extra_km_amount')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('damage_amount')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('fuel_charge')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('cleaning_charge')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('late_return_charge')->numeric()->prefix('₹'),
                    Forms\Components\TextInput::make('other_charge')->numeric()->prefix('₹'),
                    Forms\Components\Textarea::make('damage_note')->columnSpan(2),
                    Forms\Components\Textarea::make('other_charge_note')->columnSpan(2),
                    Forms\Components\Select::make('settlement_status')
                        ->options([
                            'pending' => 'Pending',
                            'balance_due' => 'Balance Due',
                            'completed' => 'Completed',
                        ])
                        ->default('pending')
                        ->native(false),
                ])
                ->columns(4)
                ->collapsed()
                ->visible(fn (?SelfDriveBooking $record): bool =>
                    (bool) $record?->exists),

            Forms\Components\Section::make('OTP & Trip Times')
                ->schema([
                    Forms\Components\TextInput::make('pickup_otp')->readOnly()->dehydrated(false),
                    Forms\Components\DateTimePicker::make('pickup_otp_verified_at')->readOnly()->dehydrated(false),
                    Forms\Components\DateTimePicker::make('trip_start_datetime')->readOnly()->dehydrated(false),
                    Forms\Components\TextInput::make('return_otp')->readOnly()->dehydrated(false),
                    Forms\Components\DateTimePicker::make('return_otp_verified_at')->readOnly()->dehydrated(false),
                    Forms\Components\DateTimePicker::make('trip_end_datetime')->readOnly()->dehydrated(false),
                    Forms\Components\DateTimePicker::make('return_admin_confirmed_at')->label('Admin return approval time')->disabled()->dehydrated(false),
                    Forms\Components\TextInput::make('return_admin_confirmed_by')->label('Approved by admin ID')->disabled()->dehydrated(false),
                    Forms\Components\Textarea::make('return_admin_reason')->label('Admin override reason')->disabled()->dehydrated(false),
                ])
                ->columns(3)
                ->collapsed()
                ->visible(fn (?SelfDriveBooking $record): bool =>
                    (bool) $record?->exists),

            Forms\Components\Section::make('Customer KYC Documents')
                ->relationship('customer')
                ->schema([
                    Forms\Components\Placeholder::make('kyc_documents_card')
                        ->hiddenLabel()
                        ->content(function ($record) {
                            if (! $record) {
                                return 'Customer not found';
                            }
                            $last4 = function ($value) {
                                $digits = preg_replace('/\s+/', '', (string) $value);
                                return $digits === '' ? null : substr($digits, -4);
                            };
                            $aadhaar = $last4($record->aadhar_number);
                            $dl = $last4($record->driving_licence_number);
                            $docs = [
                                'trip_aadhaar_front' => ['aadhar_front', 'Aadhaar Front'],
                                'trip_aadhaar_back' => ['aadhar_back', 'Aadhaar Back'],
                                'trip_licence_front' => ['driving_licence_front', 'DL Front'],
                                'trip_licence_back' => ['driving_licence_back', 'DL Back'],
                            ];
                            $tiles = '';
                            foreach ($docs as $slot => [$column, $label]) {
                                $path = $record->{$column};
                                if (is_string($path) && str_starts_with($path, 'self-drive/')) {
                                    $url = e(route('admin.customer-kyc.file', ['user' => $record->id, 'slot' => $slot], false));
                                    $image = '<a href="'.$url.'" target="_blank" rel="noopener" title="Open full size">'
                                        .'<img src="'.$url.'" alt="'.e($label).'" loading="lazy" style="width:100%;height:96px;object-fit:cover;border-radius:6px;display:block;"></a>';
                                } else {
                                    $image = '<div style="height:96px;border-radius:6px;background:rgba(127,127,127,.12);display:flex;align-items:center;justify-content:center;font-size:12px;opacity:.7;">Not uploaded</div>';
                                }
                                $tiles .= '<div style="border:1px solid rgba(127,127,127,.25);border-radius:8px;padding:6px;">'.$image
                                    .'<div style="font-size:12px;margin-top:4px;text-align:center;">'.e($label).'</div></div>';
                            }
                            $status = $record->isKycApproved()
                                ? '<span style="color:#15803d;font-weight:600;">&#10004; KYC Verified</span>'
                                : '<span style="color:#b45309;font-weight:600;">KYC Pending</span>';
                            $info = '<div style="display:flex;flex-wrap:wrap;gap:8px 20px;align-items:center;margin-bottom:10px;font-size:14px;">'
                                .$status
                                .'<span>Aadhaar: <b>'.($aadhaar ? 'XXXX XXXX '.e($aadhaar) : '&mdash;').'</b></span>'
                                .'<span>DL: <b>'.($dl ? '&bull;&bull;&bull;&bull; '.e($dl) : '&mdash;').'</b></span></div>';
                            return new \Illuminate\Support\HtmlString(
                                $info
                                .'<div style="display:grid;grid-template-columns:repeat(auto-fill,minmax(120px,1fr));gap:10px;max-width:620px;">'.$tiles.'</div>'
                                .'<div style="font-size:12px;opacity:.6;margin-top:6px;">Photo par click karke full size dekhein</div>'
                            );
                        }),
                ])

                ->collapsible()
                ->collapsed()
                ->visible(fn (?SelfDriveBooking $record): bool =>
                    (bool) $record?->exists),
        ]);
    }

    private static function buildDateTime(mixed $date, mixed $time): ?Carbon
    {
        if (blank($date) || blank($time)) {
            return null;
        }

        try {
            return Carbon::parse(
                Carbon::parse($date)->format('Y-m-d')
                . ' '
                . Carbon::parse($time)->format('H:i:s')
            );
        } catch (\Throwable) {
            return null;
        }
    }

    public static function syncRentalDateTime(Get $get, Set $set): void
    {
        $start = static::buildDateTime(
            $get('start_date'),
            $get('start_time')
        );
        $end = static::buildDateTime(
            $get('end_date'),
            $get('end_time')
        );

        $set('start_datetime', $start?->format('Y-m-d H:i:s'));
        $set('end_datetime', $end?->format('Y-m-d H:i:s'));

        /*
         * Date/time changed: force car re-selection because availability
         * may have changed for the new window.
         */
        $set('vehicle_id', null);
        $set('transporter_profile_id', null);
        $set('hourly_price', 0);
        $set('price_per_day', 0);

        static::recalculateBooking($get, $set);
    }

    public static function recalculateBooking(Get $get, Set $set): void
    {
        $start = static::buildDateTime(
            $get('start_date'),
            $get('start_time')
        );
        $end = static::buildDateTime(
            $get('end_date'),
            $get('end_time')
        );

        if (! $start || ! $end || $end->lte($start)) {
            $set('booked_hours', 0);
            $set('total_days', 0);
            $set('total_amount', 0);
            $set('gst_amount', 0);
            $set('final_amount', 0);
            static::syncPaymentFields($get, $set);
            return;
        }

        $minutes = max(1, $start->diffInMinutes($end));
        $hours = max(1, (int) ceil($minutes / 60));
        $minimum = max(1, (int) ($get('minimum_booking_hours') ?: 1));
        $billableHours = max($hours, $minimum);

        $hourly = max(0, (float) ($get('hourly_price') ?: 0));
        $daily = max(0, (float) ($get('price_per_day') ?: 0));

        /*
         * Automatic database rate:
         * - hourly rate when daily rate is unavailable;
         * - otherwise choose the cheaper DB combination of whole days +
         *   remaining hours versus charging all required 24-hour blocks.
         */
        if ($daily > 0) {
            $fullDays = intdiv($billableHours, 24);
            $remainingHours = $billableHours % 24;

            $mixedRate = ($fullDays * $daily)
                + (
                    $remainingHours > 0
                        ? min(
                            $daily,
                            $hourly > 0
                                ? $remainingHours * $hourly
                                : $daily
                        )
                        : 0
                );

            $allDailyRate = (int) ceil($billableHours / 24) * $daily;

            $databasePrice = min(
                $mixedRate > 0 ? $mixedRate : $allDailyRate,
                $allDailyRate
            );
        } else {
            $databasePrice = $billableHours * $hourly;
        }

        $delivery = max(0, (float) ($get('delivery_price') ?: 0));
        $pickup = max(0, (float) ($get('pickup_price') ?: 0));
        $discount = max(0, (float) ($get('discount_amount') ?: 0));

        $gstPercent = 18.0;
        $manual = $get('manual_price');
        $manualPrice = filled($manual)
            ? max(0, (float) $manual)
            : null;

        $set('booked_hours', $hours);
        $set('total_days', max(1, (int) ceil($hours / 24)));
        $set('gst_percent', $gstPercent);
        $set('total_amount', round($databasePrice, 2));

        if ($manualPrice !== null && $manualPrice > 0) {
            /*
             * Manual Price is GST inclusive. No extra GST is added.
             */
            $rentalTotal = max(0, $manualPrice);
            $taxable = $rentalTotal / 1.18;
            $gstAmount = $rentalTotal - $taxable;

            $set('gst_amount', round($gstAmount, 2));
            $set('final_amount', round($rentalTotal, 2));
        } else {
            /*
             * IMPORTANT:
             * DB rental price, delivery and pickup are treated as GST-inclusive.
             * GST is only calculated as a breakup and is NOT added again.
             */
            $rentalTotal = max(
                0,
                $databasePrice + $delivery + $pickup - $discount
            );

            $taxable = $rentalTotal / 1.18;
            $gstAmount = $rentalTotal - $taxable;

            $set('gst_amount', round($gstAmount, 2));
            $set('final_amount', round($rentalTotal, 2));
        }

        static::syncPaymentFields($get, $set);
    }


    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(function (Builder $query): void {
                if (! static::canViewTripFeedback()) {
                    return;
                }

                $bookingId = $query->getModel()->qualifyColumn('id');
                $reviews = static::selfDriveTripReviews()->whereColumn('trip_id', $bookingId);

                $query->addSelect([
                    'trip_rating_average' => (clone $reviews)->selectRaw('AVG(rating)'),
                    'trip_rating_count' => (clone $reviews)->selectRaw('COUNT(*)'),
                    'trip_complaint_count' => (clone $reviews)->where('rating', 1)->selectRaw('COUNT(*)'),
                ]);
            })
            ->heading(fn ($livewire): string => 'Bookings · '.$livewire->getFilteredTableQuery()->count())
            ->defaultSort('id', 'desc')
            // Compact booking list v1
            ->poll('30s')
            ->recordClasses(function (SelfDriveBooking $record): string {
                $status = strtolower(trim((string) $record->status));
                if (in_array($status, ['cancelled', 'canceled', 'cancel'], true)) {
                    return 'dc-booking-cancelled';
                }
                $closed = in_array($status, ['completed', 'returned', 'rejected', 'refunded', 'failed'], true);
                $at = now();
                if (! $closed && $record->start_datetime && $record->end_datetime
                    && $record->start_datetime->lte($at) && $record->end_datetime->gt($at)) {
                    return 'dc-booking-running';
                }
                return $status === 'pending' ? 'dc-booking-pending' : '';
            })
            ->columns([
                Tables\Columns\TextColumn::make('staffCreation.staff_name')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->getStateUsing(fn (SelfDriveBooking $record): ?string => $record->staffCreation
                        ? \App\Services\SelfDriveBookingListDetails::staffName($record->staffCreation->staff, $record->staffCreation->staff_name, (int) $record->staffCreation->staff_id) : null)
                    ->label('Created by staff')
                    ->description(fn ($record) => $record->staffCreation ? 'Staff #'.$record->staffCreation->staff_id : null)
                    ->searchable()
                    ->visible(fn () => auth()->user()?->isAdmin() === true),

                Tables\Columns\TextColumn::make('booking_no')
                    ->label('Booking')->searchable()->sortable()->copyable()->weight('bold')->wrap()
                    ->description(fn (SelfDriveBooking $record) => auth()->user()?->isAdmin() === true
                        ? \App\Services\SelfDriveBookingListDetails::staff($record) : null),
                Tables\Columns\TextColumn::make('customer.name')
                    ->label('Customer')->searchable()->wrap()
                    ->description(fn (SelfDriveBooking $record) =>
                        $record->customer?->mobile ?: 'No mobile'),
                Tables\Columns\TextColumn::make('vehicle.vehicle_number')
                    ->label('Vehicle')->searchable()->wrap()
                    ->description(fn (SelfDriveBooking $record) => \App\Services\SelfDriveBookingListDetails::vehicle($record)),
                Tables\Columns\TextColumn::make('start_datetime')
                    ->label('Start Date')->dateTime('d M y')
                    ->description(fn (SelfDriveBooking $record): ?string => $record->start_datetime?->format('h:i A'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('end_datetime')
                    ->label('End Date')->dateTime('d M y')
                    ->description(fn (SelfDriveBooking $record): ?string => $record->end_datetime?->format('h:i A'))
                    ->sortable(),
                Tables\Columns\TextColumn::make('final_amount')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Rental Total')->money('INR')->sortable(),
                Tables\Columns\TextColumn::make('security_deposit')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Security')->money('INR')->sortable(),
                Tables\Columns\TextColumn::make('paid_amount')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Paid')->money('INR')->sortable(),
                Tables\Columns\TextColumn::make('remaining_amount')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Balance')->money('INR')->sortable(),
                Tables\Columns\TextColumn::make('payment_type')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->badge()->formatStateUsing(
                        fn ($state) => $state === 'advance' ? '₹500 Advance' : 'Full'
                    ),
                Tables\Columns\TextColumn::make('payment_status')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->badge()->color(fn ($state) => match ($state) {
                        'paid' => 'success',
                        'partial' => 'warning',
                        'refunded' => 'info',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('return_draft.admin_request.reason')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Return approval request')->limit(45)->wrap()
                    ->tooltip(fn (SelfDriveBooking $record) => $record->return_draft['admin_request']['reason'] ?? null),
                Tables\Columns\TextColumn::make('return_admin_confirmed_at')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Admin return approval')->dateTime(),
                Tables\Columns\ViewColumn::make('compact_payment')
                    ->label('Payment')
                    ->view('filament.self-drive-bookings.compact-payment'),
                Tables\Columns\SelectColumn::make('status')
                    ->label('Status')->options(static::statusOptions())->selectablePlaceholder(false)
                    ->disabled(fn (): bool => static::isTransporterPanel() || auth()->user()?->canUseAdminLogin() !== true)
                    ->updateStateUsing(function (SelfDriveBooking $record, $state, $livewire): string {
                        abort_unless(! static::isTransporterPanel() && auth()->user()?->canUseAdminLogin(), 403);
                        if ($state === SelfDriveBooking::STATUS_COMPLETED) {
                            $livewire->mountTableAction('complete_booking', $record->getKey());
                            return (string) $record->status;
                        }
                        if (! array_key_exists((string) $state, static::statusOptions())) {
                            throw ValidationException::withMessages(['status' => 'Invalid booking status.']);
                        }
                        $record->status = $state;
                        $record->save();
                        Notification::make()->title('Booking status updated')->success()->send();
                        return (string) $record->status;
                    }),
                Tables\Columns\TextColumn::make('trip_feedback')
                    ->toggleable(isToggledHiddenByDefault: true)
                    ->label('Complaint / Rating')
                    ->visible(fn (): bool => static::canViewTripFeedback())
                    ->getStateUsing(function (SelfDriveBooking $record): string {
                        if (! $record->trip_rating_count) {
                            return 'No feedback';
                        }

                        return number_format((float) $record->trip_rating_average, 1)
                            .' / 5 · '.(int) $record->trip_rating_count;
                    })
                    ->description(fn (SelfDriveBooking $record): ?string =>
                        $record->trip_complaint_count
                            ? (int) $record->trip_complaint_count.' one-star report(s)'
                            : null)
                    ->action(Tables\Actions\Action::make('view_trip_feedback')
                        ->modalHeading('Complaint / Rating')
                        ->modalWidth('xl')
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Close')
                        ->modalContent(function (SelfDriveBooking $record): View {
                            abort_unless(static::canViewTripFeedback(), 403);

                            return view('filament.self-drive-bookings.trip-feedback', [
                                'reviews' => static::selfDriveTripReviews()
                                    ->where('trip_id', $record->getKey())
                                    ->orderByDesc('id')
                                    ->get(['reviewer_id', 'subject_id', 'rating', 'comment']),
                                'customerId' => (int) $record->customer_id,
                            ]);
                        })),
            ])
            ->filters([
                Tables\Filters\Filter::make('created_month')
                    ->label('Booking created month')
                    ->form([
                        Forms\Components\Select::make('month')->label('Month')
                            ->options(collect(range(1, 12))->mapWithKeys(fn (int $month): array => [
                                $month => Carbon::create(2000, $month, 1)->format('F'),
                            ])->all()),
                        Forms\Components\TextInput::make('year')->label('Year')
                            ->numeric()->minValue(1900)->maxValue(2100)->default(now()->year),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        if (blank($data['month'] ?? null)) {
                            return $query;
                        }
                        $year = filter_var($data['year'] ?? now()->year, FILTER_VALIDATE_INT);
                        $month = filter_var($data['month'], FILTER_VALIDATE_INT);
                        if (!$year || $year < 1900 || $year > 2100 || !$month || $month < 1 || $month > 12) {
                            return $query->whereRaw('1 = 0');
                        }
                        $from = Carbon::create($year, $month, 1)->startOfDay();

                        return $query->where('self_drive_bookings.created_at', '>=', $from)
                            ->where('self_drive_bookings.created_at', '<', $from->copy()->addMonth());
                    })
                    ->indicateUsing(fn (array $data): ?string => filled($data['month'] ?? null)
                        ? 'Created month '.($data['month'] ?? '').'/'.($data['year'] ?? now()->year) : null),
                Tables\Filters\SelectFilter::make('created_by_staff')
                    ->label('Created by staff')
                    ->options(fn (): array => \App\Services\SelfDriveBookingListDetails::staffOptions())
                    ->searchable()
                    ->query(function (Builder $query, array $data): Builder {
                        $staffId = $data['value'] ?? null;

                        return $query->when(filled($staffId), fn (Builder $query): Builder =>
                            $query->whereHas('staffCreation', fn (Builder $creation): Builder =>
                                $creation->where('staff_id', $staffId)));
                    })
                    ->visible(fn (): bool => ! static::isTransporterPanel() && auth()->user()?->isAdmin() === true),
                Tables\Filters\SelectFilter::make('payment_status')
                    ->options(static::paymentStatuses()),
                Tables\Filters\SelectFilter::make('status')
                    ->options(static::statusOptions()),
                Tables\Filters\SelectFilter::make('vehicle_id')
                    ->label('Select Vehicle')
                    ->relationship('vehicle', 'vehicle_number')
                    ->getOptionLabelFromRecordUsing(fn ($record): string => trim($record->vehicle_number . ' - ' . $record->model_name))
                    ->searchable(['vehicle_number', 'model_name', 'car_company_name'])
                    ->preload(),
            ])
            ->actions([
                Tables\Actions\ActionGroup::make([
                static::completeBookingAction(),
                Tables\Actions\Action::make('retry_completion_whatsapp')
                    ->label('Resend bill / refund / review')->icon('heroicon-o-chat-bubble-left-right')->color('success')
                    ->visible(fn (SelfDriveBooking $record): bool => ! static::isTransporterPanel()
                        && auth()->user()?->canUseAdminLogin() === true && $record->status === 'completed')
                    ->requiresConfirmation()
                    ->modalDescription('Retry failed invoice, security-refund and review messages. Already accepted/delivered messages are not duplicated.')
                    ->action(function (SelfDriveBooking $record): void {
                        abort_unless(! static::isTransporterPanel() && auth()->user()?->canUseAdminLogin(), 403);
                        $statuses = app(\App\Services\StaffBookingWhatsApp::class)->sendCompletionNotices($record->fresh(), true);
                        Notification::make()->title('Completion WhatsApp status')
                            ->body(collect($statuses)->map(fn ($status, $event): string => $event.': '.$status)->implode('; '))
                            ->info()->persistent()->send();
                    }),

                static::securityRefundAction(),
                \App\Filament\StaffActivityActions::booking()->visible(fn () => ! static::isTransporterPanel() && auth()->user()?->isAdmin() === true),
                Tables\Actions\EditAction::make()
                    ->visible(fn () => ! static::isTransporterPanel()),

                Tables\Actions\Action::make('receive_payment')
                    ->label('Receive Payment')
                    ->icon('heroicon-o-banknotes')
                    ->color('success')
                    ->visible(fn (SelfDriveBooking $record) =>
                        ! static::isTransporterPanel()
                        && ! \App\Services\StaffBookingPayments::manages($record->id, 'self_drive')
                        && (float) $record->remaining_amount > 0
                        && ! in_array($record->status, ['cancelled', 'rejected'], true))
                    ->form([
                        Forms\Components\Placeholder::make('payment_summary')
                            ->label('Payment Summary')
                            ->content(function (SelfDriveBooking $record): string {
                                return 'Rental: ₹' . number_format($record->effectiveRentalAmount(), 2)
                                    . ' | Security: ₹' . number_format((float) ($record->security_deposit ?? 0), 2)
                                    . ' | Paid: ₹' . number_format((float) ($record->paid_amount ?? 0), 2)
                                    . ' | Balance: ₹' . number_format((float) ($record->remaining_amount ?? 0), 2);
                            })
                            ->columnSpanFull(),

                        Forms\Components\TextInput::make('amount')
                            ->label('Amount')
                            ->numeric()
                            ->prefix('₹')
                            ->required()
                            ->minValue(1)
                            ->maxValue(fn (SelfDriveBooking $record): float =>
                                max(1, (float) $record->remaining_amount))
                            ->helperText(fn (SelfDriveBooking $record): string =>
                                'Maximum current balance: ₹'
                                . number_format((float) $record->remaining_amount, 2)),

                        Forms\Components\Select::make('method')
                            ->label('Method')
                            ->options(static::paymentMethods())
                            ->required()
                            ->native(false)
                            ->live(),

                        Forms\Components\TextInput::make('reference')
                            ->label('Reference')
                            ->placeholder('UPI / Bank / Card reference (optional)')
                            ->visible(fn (Get $get): bool =>
                                $get('method') !== 'razorpay_link'),
                    ])
                    ->action(function (SelfDriveBooking $record, array $data): void {
                        abort_if(\App\Services\StaffBookingPayments::manages($record->id, 'self_drive'),
                            409, 'Use the Staff App to collect payment for this booking.');
                        $record->loadMissing(['customer', 'vehicle']);

                        $amount = round((float) $data['amount'], 2);
                        $balance = round((float) $record->remaining_amount, 2);
                        $method = (string) $data['method'];

                        if ($amount <= 0) {
                            throw ValidationException::withMessages([
                                'amount' => 'Valid payment amount required hai.',
                            ]);
                        }

                        if ($amount > $balance + 0.009) {
                            throw ValidationException::withMessages([
                                'amount' => 'Amount current balance se zyada nahi ho sakta.',
                            ]);
                        }

                        /*
                         * RAZORPAY PAYMENT LINK:
                         * Creating/sending a link does NOT mark payment as received.
                         * Razorpay webhook will update paid/balance after actual payment.
                         */
                        if ($method === 'razorpay_link') {
                            $referenceId = 'SDPL-'
                                . $record->id
                                . '-'
                                . now()->format('YmdHis');

                            $result = RazorpayService::createPaymentLink(
                                amount: $amount,
                                referenceId: $referenceId,
                                description: 'Dura Cabs Self Drive - ' . $record->booking_no,
                                customer: [
                                    'name' => $record->customer?->name ?? 'Customer',
                                    'contact' => $record->customer?->mobile ?? '',
                                    'email' => $record->customer?->email ?? '',
                                ],
                                notes: [
                                    'booking_id' => (string) $record->id,
                                    'booking_no' => (string) $record->booking_no,
                                    'booking_source' => 'self_drive',
                                    'requested_amount' => number_format($amount, 2, '.', ''),
                                ],
                            );

                            if (! (bool) ($result['status'] ?? false)) {
                                throw ValidationException::withMessages([
                                    'amount' => (string) (
                                        $result['message']
                                        ?? 'Razorpay payment link create nahi ho saka.'
                                    ),
                                ]);
                            }

                            $linkData = is_array($result['data'] ?? null)
                                ? $result['data']
                                : [];

                            $paymentLink = trim((string) ($linkData['short_url'] ?? ''));
                            $paymentLinkId = trim((string) ($linkData['id'] ?? ''));

                            if ($paymentLink === '') {
                                throw ValidationException::withMessages([
                                    'amount' => 'Razorpay ne valid payment URL return nahi kiya.',
                                ]);
                            }

                            /*
                             * Store latest link reference only.
                             * IMPORTANT: do not change paid_amount/payment_status here.
                             */
                            $record->payment_method = 'razorpay';
                            $record->payment_reference = $paymentLinkId !== ''
                                ? $paymentLinkId
                                : $paymentLink;
                            $record->save();

                            $mobile = trim((string) ($record->customer?->mobile ?? ''));
                            $whatsAppSent = false;

                            if ($mobile !== '') {
                                $wa = WhatsAppService::sendByKey(
                                    templateKey: 'payment_reminder',
                                    number: $mobile,
                                    bodyParameters: [
                                        (string) ($record->customer?->name ?? 'Customer'),
                                        (string) ($record->booking_no ?: $record->id),
                                        number_format($amount, 2, '.', ''),
                                        $paymentLink,
                                    ]
                                );

                                $whatsAppSent = (bool) (
                                    $wa['status']
                                    ?? $wa['success']
                                    ?? false
                                );
                            }

                            Notification::make()
                                ->title(
                                    $whatsAppSent
                                        ? 'Payment link sent'
                                        : 'Payment link created'
                                )
                                ->body(
                                    '₹' . number_format($amount, 2)
                                    . ' Razorpay link: '
                                    . $paymentLink
                                    . (
                                        $whatsAppSent
                                            ? ' | WhatsApp sent.'
                                            : ' | WhatsApp template send failed/not configured.'
                                    )
                                )
                                ->success()
                                ->persistent()
                                ->send();

                            return;
                        }

                        /*
                         * CASH / UPI / BANK / CARD:
                         * Admin is confirming that money has actually been received.
                         */
                        $record->paid_amount =
                            (float) $record->paid_amount + $amount;
                        $record->payment_method = $method;
                        $record->payment_reference = $data['reference'] ?? null;
                        $record->syncPayment();

                        if (
                            $record->payment_status === 'paid'
                            && (float) $record->remaining_amount <= 0.009
                            && (
                                filled($record->trip_end_datetime)
                                && filled($record->final_bill_generated_at)
                                && (filled($record->return_otp_verified_at) || (
                                    filled($record->return_admin_confirmed_at)
                                    && filled($record->return_admin_confirmed_by)
                                    && filled($record->return_admin_reason)
                                ))
                            )
                        ) {
                            $record->status = SelfDriveBooking::STATUS_COMPLETED;
                            $record->booking_status = 'completed';
                            $record->settlement_status = 'completed';
                            $record->completed_at = $record->completed_at ?: now();
                        }

                        $record->save();

                        $record->sendSelfDriveTemplate(
                            'selfdrive_payment_received',
                            ['received_amount' => number_format($amount, 2, '.', '')]
                        );

                        Notification::make()
                            ->title('Payment received')
                            ->body(
                                '₹' . number_format($amount, 2)
                                . ' received via '
                                . Str::headline($method)
                                . '.'
                            )
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('vendor_confirm')
                    ->label('Approve Booking')
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (SelfDriveBooking $record) =>
                        $record->vendor_confirmation_status === 'pending'
                        && $record->booking_status !== 'pending_payment'
                        && ! in_array($record->status, [
                            SelfDriveBooking::STATUS_CANCELLED,
                            'rejected',
                            SelfDriveBooking::STATUS_COMPLETED,
                        ], true))
                    ->requiresConfirmation()
                    ->action(function (SelfDriveBooking $record): void {
                        abort_if($record->booking_status === 'pending_payment', 409, 'Confirm the payment before approving this booking.');
                        $admin = ! static::isTransporterPanel();
                        abort_if($admin && ! auth()->user()?->canUseAdminLogin(), 403);

                        $customer = $record->customer;
                        $approved = $customer?->isKycApproved() ?? false;
                        $complete = $customer?->hasCompleteKyc() ?? false;
                        $rejected = $admin && ($record->document_status === 'rejected'
                            || $customer?->kyc_status === User::KYC_VENDOR_REJECTED);
                        $confirmed = ! $rejected && ($approved || $admin);
                        $documents = $admin ? $record->document_status : ($approved
                            ? 'approved'
                            : ($complete ? 'under_verification' : 'not_uploaded'));

                        $record->update([
                            'vendor_confirmation_status' => 'confirmed',
                            'vendor_confirmed_at' => now(),
                            'document_status' => $documents,
                            'booking_status' => match (true) {
                                $confirmed => 'confirmed',
                                $rejected => 'documents_rejected',
                                $complete => 'documents_under_verification',
                                default => 'documents_required',
                            },
                            'status' => $confirmed ? SelfDriveBooking::STATUS_CONFIRMED : SelfDriveBooking::STATUS_PENDING,
                            'booking_confirmed_at' => $confirmed ? now() : null,
                        ]);

                        Notification::make()
                            ->title('Booking approved')
                            ->body(
                                match (true) {
                                    $rejected => 'The recorded document rejection must be resolved before pickup.',
                                    $admin => 'Use Start Trip when you hand over the vehicle.',
                                    $approved => 'Customer KYC already approved. Pickup OTP can now be generated.',
                                    default => 'Customer can now upload Aadhaar and Driving Licence.',
                                }
                            )
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('vendor_reject')
                    ->label('Reject Booking')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (SelfDriveBooking $record) =>
                        $record->vendor_confirmation_status === 'pending'
                        && ! in_array($record->status, [
                            SelfDriveBooking::STATUS_CANCELLED,
                            SelfDriveBooking::STATUS_COMPLETED,
                        ], true))
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Rejection Reason')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->requiresConfirmation()
                    ->action(function (SelfDriveBooking $record, array $data): void {
                        $record->update([
                            'vendor_confirmation_status' => 'rejected',
                            'vendor_rejected_at' => now(),
                            'vendor_rejection_reason' => $data['reason'],
                            'booking_status' => 'vendor_rejected',
                            'status' => SelfDriveBooking::STATUS_CANCELLED,
                            'refund_status' => (float) $record->paid_amount > 0
                                ? 'pending'
                                : 'not_applicable',
                        ]);

                        Notification::make()
                            ->title('Booking rejected')
                            ->danger()
                            ->send();
                    }),

                Tables\Actions\Action::make('approve_documents')
                    ->label('Approve Documents')
                    ->icon('heroicon-o-shield-check')
                    ->color('success')
                    ->visible(fn (SelfDriveBooking $record) =>
                        static::isTransporterPanel()
                        && $record->vendor_confirmation_status === 'confirmed'
                        && $record->document_status === 'under_verification'
                        && ! in_array($record->status, [
                            SelfDriveBooking::STATUS_CANCELLED,
                            SelfDriveBooking::STATUS_COMPLETED,
                        ], true))
                    ->requiresConfirmation()
                    ->action(function (SelfDriveBooking $record): void {
                        abort_unless(static::isTransporterPanel(), 403);

                        if (! $record->customer?->hasCompleteKyc()) {
                            throw ValidationException::withMessages([
                                'documents' => 'Customer Aadhaar and Driving Licence are incomplete.',
                            ]);
                        }

                        $record->customer->update([
                            'kyc_status' => User::KYC_VENDOR_APPROVED,
                        ]);

                        $record->update([
                            'document_status' => 'approved',
                            'documents_verified_at' => now(),
                            'booking_confirmed_at' => now(),
                            'booking_status' => 'confirmed',
                            'status' => SelfDriveBooking::STATUS_CONFIRMED,
                        ]);

                        Notification::make()
                            ->title('Customer documents approved')
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('reject_documents')
                    ->label('Reject Documents')
                    ->icon('heroicon-o-shield-exclamation')
                    ->color('danger')
                    ->visible(fn (SelfDriveBooking $record) =>
                        $record->vendor_confirmation_status === 'confirmed'
                        && $record->document_status === 'under_verification'
                        && ! in_array($record->status, [
                            SelfDriveBooking::STATUS_CANCELLED,
                            SelfDriveBooking::STATUS_COMPLETED,
                        ], true))
                    ->form([
                        Forms\Components\Textarea::make('reason')
                            ->label('Rejection Reason')
                            ->required()
                            ->maxLength(1000),
                    ])
                    ->action(function (SelfDriveBooking $record, array $data): void {
                        $record->customer?->update([
                            'kyc_status' => User::KYC_VENDOR_REJECTED,
                        ]);

                        $record->update([
                            'document_status' => 'rejected',
                            'documents_rejected_at' => now(),
                            'document_rejection_reason' => $data['reason'],
                            'booking_status' => 'documents_rejected',
                            'status' => SelfDriveBooking::STATUS_PENDING,
                        ]);

                        Notification::make()
                            ->title('Customer documents rejected')
                            ->danger()
                            ->send();
                    }),

                Tables\Actions\Action::make('generate_pickup_otp')
                    ->label('Pickup OTP')
                    ->icon('heroicon-o-key')
                    ->visible(fn (SelfDriveBooking $record) =>
                        static::isTransporterPanel()
                        && $record->vendor_confirmation_status === 'confirmed'
                        && $record->document_status === 'approved'
                        && blank($record->pickup_otp_verified_at)
                        && ! in_array($record->status, [
                            SelfDriveBooking::STATUS_RUNNING,
                            SelfDriveBooking::STATUS_COMPLETED,
                            SelfDriveBooking::STATUS_CANCELLED,
                        ], true))
                    ->requiresConfirmation()
                    ->action(function (SelfDriveBooking $record): void {
                        abort_unless(static::isTransporterPanel(), 403);

                        $otp = (string) random_int(1000, 9999);

                        $record->update([
                            'pickup_otp' => $otp,
                            'pickup_otp_generated_at' => now(),
                            'pickup_otp_expires_at' => now()->addMinutes(30),
                            'pickup_otp_attempts' => 0,
                            'booking_status' => 'pickup_otp_generated',
                            'status' => SelfDriveBooking::STATUS_CONFIRMED,
                        ]);

                        $record->sendSelfDriveTemplate(
                            'selfdrive_pickup_otp',
                            ['otp' => $otp]
                        );

                        Notification::make()
                            ->title("Pickup OTP: {$otp}")
                            ->body('OTP verification ke baad customer Start KM aur pickup photos upload karega.')
                            ->success()
                            ->persistent()
                            ->send();
                    }),

                Tables\Actions\Action::make('verify_pickup_otp')
                    ->label('Verify Pickup OTP')
                    ->icon('heroicon-o-check-badge')
                    ->color('success')
                    ->visible(fn (SelfDriveBooking $record) =>
                        static::isTransporterPanel()
                        && filled($record->pickup_otp)
                        && blank($record->pickup_otp_verified_at)
                        && ! in_array($record->status, [
                            SelfDriveBooking::STATUS_RUNNING,
                            SelfDriveBooking::STATUS_COMPLETED,
                            SelfDriveBooking::STATUS_CANCELLED,
                        ], true))
                    ->form([
                        Forms\Components\TextInput::make('otp')
                            ->label('Pickup OTP')
                            ->required()
                            ->numeric(),
                        Forms\Components\TextInput::make('start_km')
                            ->label('Start KM')
                            ->numeric()
                            ->required()
                            ->minValue(0),
                    ])
                    ->action(function (SelfDriveBooking $record, array $data): void {
                        abort_unless(static::isTransporterPanel(), 403);

                        if (
                            blank($record->pickup_otp)
                            || ! hash_equals((string) $record->pickup_otp, (string) $data['otp'])
                        ) {
                            throw ValidationException::withMessages([
                                'otp' => 'Pickup OTP galat hai.',
                            ]);
                        }

                        if (
                            $record->pickup_otp_expires_at
                            && now()->gt($record->pickup_otp_expires_at)
                        ) {
                            throw ValidationException::withMessages([
                                'otp' => 'Pickup OTP expire ho chuka hai. Naya OTP generate karein.',
                            ]);
                        }

                        $record->update([
                            'pickup_otp_verified_at' => now(),
                            'trip_start_datetime' => now(),
                            'start_km' => $data['start_km'],
                            'booking_status' => 'running',
                            'status' => SelfDriveBooking::STATUS_RUNNING,
                        ]);

                        Notification::make()
                            ->title('Pickup OTP verified')
                            ->body('Trip status Running kar diya gaya hai.')
                            ->success()
                            ->send();
                    }),

                Tables\Actions\Action::make('start_trip')
                    ->label('Start Trip')
                    ->icon('heroicon-o-play')
                    ->color('success')
                    ->visible(fn (SelfDriveBooking $record) => static::canStartAdminTrip($record))
                    ->modalDescription('Confirm that the vehicle is being handed over and enter the odometer reading.')
                    ->modalSubmitActionLabel('Start Trip')
                    ->form([
                        Forms\Components\TextInput::make('start_km')
                            ->label('Start KM')
                            ->default(fn (SelfDriveBooking $record) => $record->start_km)
                            ->numeric()
                            ->required()
                            ->minValue(0),
                    ])
                    ->action(function (SelfDriveBooking $record, array $data): void {
                        abort_unless(! static::isTransporterPanel() && auth()->user()?->canUseAdminLogin(), 403);

                        $record->getConnection()->transaction(function () use ($record, $data): void {
                            $booking = SelfDriveBooking::query()->lockForUpdate()->findOrFail($record->getKey());
                            if (! static::canStartAdminTrip($booking)) {
                                throw ValidationException::withMessages([
                                    'start_km' => 'This booking can no longer be started. Refresh the list.',
                                ]);
                            }

                            $saved = $booking->update([
                                'trip_start_datetime' => now(),
                                'start_km' => $data['start_km'],
                                'booking_confirmed_at' => $booking->booking_confirmed_at ?? now(),
                                'booking_status' => 'running',
                                'status' => SelfDriveBooking::STATUS_RUNNING,
                            ]);
                            if (! $saved) {
                                throw ValidationException::withMessages([
                                    'start_km' => 'The trip could not be saved. Refresh the list and try again.',
                                ]);
                            }
                        });

                        Notification::make()->title('Trip started')->success()->send();
                    }),

                static::adminReturnAction(),

                Tables\Actions\Action::make('invoice_pdf')
                    ->label('Invoice PDF')
                    ->icon('heroicon-o-document-arrow-down')
                    ->color('success')
                    ->visible(fn (): bool => Route::has('invoice.shared'))
                    ->url(fn (SelfDriveBooking $record): string =>
                        URL::temporarySignedRoute(
                            'invoice.shared',
                            now()->addMinutes(30),
                            [
                                'booking' => $record->booking_no,
                            ]
                        )
                    )
                    ->openUrlInNewTab(),

                Tables\Actions\Action::make('rental_agreement_pdf')
                    ->label('Rental Agreement PDF')
                    ->icon('heroicon-o-document-text')
                    ->color('info')
                    ->visible(fn (): bool =>
                        Route::has('self-drive.agreement.shared'))
                    ->url(fn (SelfDriveBooking $record): string =>
                        URL::temporarySignedRoute(
                            'self-drive.agreement.shared',
                            now()->addMinutes(30),
                            [
                                'booking' => $record->booking_no,
                            ]
                        )
                    )
                    ->openUrlInNewTab(),

                \App\Filament\SelfDriveDeleteActions::configure(Tables\Actions\DeleteAction::make()),
                ])->label('Actions')->icon('heroicon-m-ellipsis-horizontal')->button()->size('xs')->color('gray'),
            ])
            ->bulkActions([
                Tables\Actions\BulkActionGroup::make([
                    \App\Filament\SelfDriveDeleteActions::configure(Tables\Actions\DeleteBulkAction::make()),
                ]),
            ]);
    }

    public static function securityRefundForm(): array
    {
        $showOverride = fn (SelfDriveBooking $record): bool =>
            (auth()->user()?->isAdmin() ?? false) && SelfDriveSecurityRefundService::requiresAdminOverride($record);

        return [
            Forms\Components\Placeholder::make('refund_available')->label('Available to refund')
                ->content(function (SelfDriveBooking $record): string {
                    $pending = SelfDriveSecurityRefundService::summary($record)['pending'];

                    return $pending === null ? 'Review the earlier refund before recording another.' : '₹'.$pending;
                }),
            Forms\Components\Grid::make(['default' => 1, 'sm' => 2])->schema([
                Forms\Components\TextInput::make('amount')->label('Amount already refunded')->prefix('₹')
                    ->numeric()->required()->minValue(0.01)
                    ->default(fn (SelfDriveBooking $record) => SelfDriveSecurityRefundService::summary($record)['pending']),
                Forms\Components\Select::make('method')->label('Refund mode')->options(['cash' => 'Cash', 'online' => 'Online (UPI / Bank / Gateway)'])
                    ->required()->live(),
                Forms\Components\DateTimePicker::make('refunded_at')->label('Refund date and time')
                    ->required()->maxDate(now())->default(fn () => now()),
                Forms\Components\TextInput::make('reference')
                    ->label(fn (Get $get): string => $get('method') === 'online' ? 'Transaction reference' : 'Cash reference (optional)')
                    ->maxLength(200)->visible(fn (Get $get): bool => filled($get('method')))
                    ->required(fn (Get $get): bool => $get('method') === 'online'),
            ]),
            Forms\Components\Checkbox::make('confirmed')
                ->label(fn (SelfDriveBooking $record): string => $showOverride($record)
                    ? 'I collected the deposit and already paid this refund. Skip return, bill and payment checks.'
                    : 'I already paid this refund to the customer')
                ->accepted()->required(),
            Forms\Components\TextInput::make('override_reason')->label('Reason for skipping checks')
                ->maxLength(500)->visible($showOverride)->dehydrated($showOverride)->required($showOverride),
            Forms\Components\Section::make('Refund history and optional comment')->collapsible()->collapsed()
                ->schema([
                    Forms\Components\Placeholder::make('security_summary')->label('Refund history')
                        ->content(function (SelfDriveBooking $record): string {
                            $summary = SelfDriveSecurityRefundService::summary($record);
                            $text = 'Deposit ₹'.$summary['deposit'].' · Refunded ₹'.$summary['refunded'];
                            foreach ($summary['history'] as $entry) {
                                $text .= ' | ₹'.$entry['amount'].' / '.ucfirst($entry['method']).' / '.$entry['refunded_at']
                                    .' / '.($entry['reference'] ?: 'Cash').' / '.$entry['note'];
                                if (filled($entry['override_reason'] ?? null)) {
                                    $text .= ' / Admin override: '.$entry['override_reason'];
                                }
                            }

                            return $text;
                        }),
                    Forms\Components\Textarea::make('note')->label('Refund comment')->rows(2)->maxLength(2000),
                ]),
            Forms\Components\Hidden::make('request_key')->default(fn () => (string) Str::uuid()),
        ];
    }

    public static function securityRefundAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('security_refund')->label('Security Refund')->icon('heroicon-o-arrow-uturn-left')
            ->visible(fn (SelfDriveBooking $record) => ! static::isTransporterPanel()
                && auth()->user()?->canUseAdminLogin() && $record->booking_type === 'car'
                && (float) $record->security_deposit > 0)
            ->modalWidth('xl')
            ->modalCloseButton()
            ->closeModalByEscaping()
            ->closeModalByClickingAway()
            ->stickyModalFooter()
            ->modalSubmitActionLabel('Record refund')
            ->modalCancelActionLabel('Cancel')
            ->form(static::securityRefundForm())
            ->action(function (SelfDriveBooking $record, array $data, Tables\Actions\Action $action): void {
                abort_unless(! static::isTransporterPanel() && auth()->user()?->canUseAdminLogin(), 403);
                try {
                    app(SelfDriveSecurityRefundService::class)->record($record->id, $data, (int) auth()->id());
                } catch (ValidationException $exception) {
                    Notification::make()->title('Refund could not be recorded')
                        ->body($exception->getMessage())->danger()->send();
                    $action->halt();
                }
                Notification::make()->title('Actual security refund recorded')->success()->send();
            });
    }

    private static function canStartAdminTrip(SelfDriveBooking $record): bool
    {
        return ! static::isTransporterPanel()
            && (auth()->user()?->canUseAdminLogin() ?? false)
            && in_array($record->booking_type, ['car', null], true)
            && $record->vendor_confirmation_status === 'confirmed'
            && in_array($record->status, [SelfDriveBooking::STATUS_PENDING, SelfDriveBooking::STATUS_CONFIRMED], true)
            && blank($record->trip_start_datetime)
            && blank($record->trip_end_datetime)
            && ! in_array($record->booking_status, ['cancelled', 'rejected', 'vendor_rejected', 'failed', 'completed', 'documents_rejected'], true)
            && $record->document_status !== 'rejected'
            && $record->customer?->kyc_status !== User::KYC_VENDOR_REJECTED;
    }

    public static function returnInput(Get $get): array
    {
        $result = [];
        foreach (['returned_at', 'end_km', 'fuel', 'note', 'damage_amount', 'fuel_charge',
            'cleaning_charge', 'other_charge', 'reason', 'started_at', 'start_km'] as $key) {
            $result[$key] = $get($key);
        }
        return $result;
    }

    public static function returnOverrideForm(): array
    {
        $refreshBill = function (SelfDriveBooking $record, Get $get, Set $set): void {
            $set('confirmation', null);
            $input = static::returnInput($get);
            $pickup = strtotime((string) $input['started_at']);
            $return = strtotime((string) $input['returned_at']);

            if ($pickup !== false && $return !== false && $return <= $pickup) {
                $set('return_preview', 'Actual return must be after actual pickup. Check the dates and AM/PM.');
                return;
            }
            if (is_numeric($input['start_km']) && is_numeric($input['end_km']) && $input['end_km'] < $input['start_km']) {
                $set('return_preview', 'End KM must be at least Start KM. Enter the total odometer reading.');
                return;
            }

            try {
                $bill = app(\App\Services\PartnerReturnCompletionService::class)->preview($record, $input, true);
                $set('return_preview', 'Base rental: ₹'.number_format($bill['base_rental'], 2)
                    .' | Extra time: ₹'.number_format($bill['extra_hour_amount'], 2)
                    .' | Extra KM: ₹'.number_format($bill['extra_km_amount'], 2)
                    .' | Damage / fuel / cleaning / late / other: ₹'.number_format(
                        $bill['damage_amount'] + $bill['fuel_charge'] + $bill['cleaning_charge']
                        + $bill['late_return_charge'] + $bill['other_charge'], 2)
                    .' | Rental including return charges: ₹'.number_format($bill['rental'], 2)
                    .' | Security: ₹'.number_format($bill['security_deposit'], 2)
                    .' | Payable: ₹'.number_format($bill['payable'], 2)
                    .' | Paid: ₹'.number_format($bill['paid'], 2)
                    .' | Balance: ₹'.number_format($bill['balance_due'], 2));
                $set('confirmation', $bill['confirmation']);
            } catch (ValidationException $e) {
                $set('return_preview', collect($e->errors())->flatten()->first() ?? 'Fill actual return details.');
            }
        };

        $inputs = [
            Forms\Components\DateTimePicker::make('started_at')->label('Actual pickup date / time')
                ->default(fn (SelfDriveBooking $record) => $record->trip_start_datetime
                    ?? $record->return_draft['details']['started_at'] ?? null)
                ->readOnly(fn (SelfDriveBooking $record) => filled($record->trip_start_datetime))
                ->helperText(fn (SelfDriveBooking $record) => $record->trip_start_datetime
                    ? 'Recorded actual pickup time will be used.'
                    : 'Enter the actual handover date and time if it was not saved.')
                ->required(fn (SelfDriveBooking $record) => ! $record->trip_start_datetime)
                ->maxDate(now())->live(onBlur: true),
            Forms\Components\TextInput::make('start_km')->label('Start KM')->numeric()->minValue(0)
                ->required(fn (SelfDriveBooking $record): bool => $record->start_km === null)
                ->default(fn (SelfDriveBooking $record) => $record->start_km ?? $record->return_draft['details']['start_km'] ?? null)
                ->readOnly(fn (SelfDriveBooking $record) => filled($record->start_km))->live(onBlur: true),
            Forms\Components\DateTimePicker::make('returned_at')->label('Actual return date / time')->required()->maxDate(now())
                ->default(fn (SelfDriveBooking $record) => $record->trip_end_datetime ?? $record->return_draft['details']['returned_at'] ?? null)
                ->after('started_at')
                ->live(onBlur: true),
            Forms\Components\TextInput::make('end_km')->label('End KM')->numeric()->required()
                ->minValue(fn (Get $get): float => max(0, (float) $get('start_km')))
                ->default(fn (SelfDriveBooking $record) => $record->end_km ?? $record->return_draft['details']['end_km'] ?? null)->live(onBlur: true),
            Forms\Components\Select::make('fuel')->label('Return fuel')->required()
                ->options(['empty'=>'Empty','quarter'=>'1/4','half'=>'1/2','three_quarters'=>'3/4','full'=>'Full'])
                ->default(fn (SelfDriveBooking $record) => $record->return_draft['details']['fuel'] ?? $record->drop_fuel_level)->live(),
            ...array_map(fn ($key) => Forms\Components\TextInput::make($key)->numeric()->minValue(0)->prefix('₹')
                ->default(fn (SelfDriveBooking $record) => $record->{$key} ?? 0)->live(onBlur: true),
                ['damage_amount','fuel_charge','cleaning_charge','other_charge']),
            Forms\Components\Textarea::make('note')->label('Inspection / extra charge note')->maxLength(2000)->live(onBlur: true)
                ->required(fn (Get $get) => collect(['damage_amount', 'fuel_charge', 'cleaning_charge', 'other_charge'])
                    ->contains(fn ($key) => is_numeric($get($key)) && (float) $get($key) > 0))
                ->helperText('Explain any damage, fuel, cleaning or other charge greater than zero.')
                ->default(fn (SelfDriveBooking $record) => $record->return_draft['details']['note'] ?? $record->damage_note),
            Forms\Components\Textarea::make('reason')->label('Return confirmation note')
                ->default('Vehicle return confirmed in the admin panel.')
                ->required()->minLength(10)
                ->maxLength(2000)->live(onBlur: true),
        ];

        foreach ($inputs as $input) {
            $input->afterStateUpdated($refreshBill);
        }

        return [
            Forms\Components\Placeholder::make('request_reason')->label('Host request / previous approval')
                ->visible(fn (SelfDriveBooking $record) => filled($record->return_draft['admin_request']['reason'] ?? $record->return_admin_reason))
                ->content(fn (SelfDriveBooking $record) => $record->return_draft['admin_request']['reason']
                    ?? $record->return_admin_reason),
            Forms\Components\Placeholder::make('return_photos')->label('Host return photos')
                ->content(function (SelfDriveBooking $record) {
                    $links = [];
                    foreach (array_keys($record->return_draft['photos'] ?? []) as $slot) {
                        if (! in_array($slot, ['front','back','left','right'], true)) continue;
                        $url = url('api/v1/partner/admin-return/'.$record->id.'/photo/'.$slot);
                        $links[] = '<a href="'.e($url).'" target="_blank" rel="noopener noreferrer">View '.e($slot).' photo</a>';
                    }
                    return new \Illuminate\Support\HtmlString($links ? implode(' | ', $links) : 'No return photos uploaded.');
                }),
            ...$inputs,
            Forms\Components\Placeholder::make('bill_preview')->label('Final bill preview')
                ->content(fn (Get $get): string => $get('return_preview') ?? 'Fill actual return details.'),
            Forms\Components\Hidden::make('return_preview')->dehydrated(false),
            Forms\Components\Hidden::make('confirmation')->afterStateHydrated($refreshBill),
        ];
    }

    public static function completeBookingAction(): Tables\Actions\Action
    {
        // minimal-completion-v2
        // completion-security-refund-v3
        return Tables\Actions\Action::make('complete_booking')
            ->label('Complete booking')->icon('heroicon-o-check-circle')->color('success')
            ->visible(fn (SelfDriveBooking $record): bool => ! static::isTransporterPanel()
                && auth()->user()?->canUseAdminLogin() === true
                && !in_array($record->status, ['completed', 'cancelled', 'rejected', 'failed'], true))
            ->modalHeading(fn (SelfDriveBooking $record): string => 'Complete '.$record->booking_no)
            ->modalDescription('Saved trip/booking dates use hongi. Vehicle return aur received payment confirm karein.')
            ->modalWidth('2xl')->modalSubmitActionLabel('Complete & save')
            ->form(function (SelfDriveBooking $record): array {
                $completion = app(\App\Services\AdminSelfDriveCompletion::class);
                $returned = $completion->returned($record);
                $refresh = function (Get $get, Set $set) use ($completion, $record): void {
                    $set('confirmation', null);
                    $set('money_received', false);
                    $input = [];
                    foreach (['quick_at', 'start_km', 'end_km', 'fuel'] as $key) $input[$key] = $get($key);
                    try {
                        $bill = $completion->quickPreview($record, $input);
                        $set('quick_balance', $bill['balance_due']);
                        $set('received_amount', number_format((float) $bill['balance_due'], 2, '.', ''));
                        $set('confirmation', $bill['confirmation'] ?? null);
                        $set('quick_bill', 'Rent ₹'.number_format($bill['rental'], 2)
                            .' · Security ₹'.number_format($bill['security_deposit'], 2)
                            .' · Paid ₹'.number_format($bill['paid'], 2)
                            .' · Balance ₹'.number_format($bill['balance_due'], 2));
                    } catch (ValidationException $e) {
                        $set('quick_balance', null);
                        $set('received_amount', 0);
                        $set('quick_bill', collect($e->errors())->flatten()->first() ?? 'Fill KM and return fuel.');
                    }
                };
                $tripFields = $returned ? [] : [
                    Forms\Components\TextInput::make('start_km')->label('Start KM')->numeric()->minValue(0)
                        ->visible($record->start_km === null)->required($record->start_km === null)
                        ->default($record->start_km ?? data_get($record->return_draft, 'details.start_km'))
                        ->live(onBlur: true)->afterStateUpdated($refresh),
                    Forms\Components\TextInput::make('end_km')->label('End KM')->numeric()->minValue(0)->required()
                        ->default($record->end_km ?? data_get($record->return_draft, 'details.end_km'))
                        ->live(onBlur: true)->afterStateUpdated($refresh),
                    Forms\Components\Select::make('fuel')->label('Return fuel')->required()
                        ->options(['empty'=>'Empty','quarter'=>'1/4','half'=>'1/2','three_quarters'=>'3/4','full'=>'Full'])
                        ->default($record->drop_fuel_level ?? data_get($record->return_draft, 'details.fuel'))
                        ->live()->afterStateUpdated($refresh),
                ];
                return [
                    Forms\Components\Hidden::make('completion_request')->default(fn (): string => (string) Str::uuid()),
                    Forms\Components\Hidden::make('completion_version')->default(fn (): string => $completion->version($record)),
                    Forms\Components\Hidden::make('quick_at')->default(now()->format('Y-m-d H:i:s')),
                    Forms\Components\Grid::make($record->start_km === null ? 3 : 2)->schema($tripFields)->visible(! $returned),
                    Forms\Components\Placeholder::make('quick_summary')->label('Final bill')
                        ->content(fn (Get $get): string => $get('quick_bill') ?? 'Fill KM and return fuel.'),
                    Forms\Components\Hidden::make('quick_bill')->dehydrated(false),
                    Forms\Components\Hidden::make('quick_balance')->dehydrated(false),
                    Forms\Components\Hidden::make('confirmation')->afterStateHydrated($refresh),
                    Forms\Components\Grid::make(2)->schema([
                        Forms\Components\TextInput::make('received_amount')->label('Payment received')->prefix('₹')
                            ->numeric()->minValue(0)->required()->default(0),
                        Forms\Components\Select::make('received_method')->label('Method')->native(false)
                            ->options(['cash'=>'Cash','upi'=>'UPI','bank'=>'Bank transfer','card'=>'Card'])
                            ->default('cash')->required()->live(),
                        Forms\Components\TextInput::make('received_reference')->label('Transaction reference')->maxLength(200)
                            ->visible(fn (Get $get): bool => filled($get('received_method')) && $get('received_method') !== 'cash')
                            ->required(fn (Get $get): bool => filled($get('received_method')) && $get('received_method') !== 'cash')
                            ->columnSpanFull(),
                        Forms\Components\Checkbox::make('money_received')->label('Payment actually receive ho gaya hai')
                            ->default(false)->columnSpanFull(),
                    ])->visible(fn (Get $get): bool => (float) $get('quick_balance') > 0),
                    Forms\Components\Checkbox::make('refund_security')
                        ->label('Security refund record karein (available ₹'.number_format((float) (SelfDriveSecurityRefundService::summary($record)['pending'] ?? 0), 2).')')
                        ->default(false)->live()
                        ->visible((float) (SelfDriveSecurityRefundService::summary($record)['pending'] ?? 0) > 0),
                    Forms\Components\Grid::make(2)->schema([
                        Forms\Components\TextInput::make('security_refund_amount')->label('Security refund')->prefix('₹')
                            ->numeric()->minValue(0.01)->required()
                            ->default(SelfDriveSecurityRefundService::summary($record)['pending']),
                        Forms\Components\Select::make('security_refund_method')->label('Refund method')
                            ->options(['cash'=>'Cash','online'=>'UPI / Bank / Gateway paid'])->default('cash')->required()->live(),
                        Forms\Components\TextInput::make('security_refund_reference')->label('Refund transaction reference')
                            ->maxLength(200)->required(fn (Get $get): bool => $get('security_refund_method') === 'online')
                            ->visible(fn (Get $get): bool => $get('security_refund_method') === 'online')->columnSpanFull(),
                        Forms\Components\Checkbox::make('security_refund_confirmed')
                            ->label('Ye refund customer ko de diya hai')->default(false)->columnSpanFull(),
                    ])->visible(fn (Get $get): bool => (bool) $get('refund_security')),

                ];
            })
            ->action(function (SelfDriveBooking $record, array $data, Tables\Actions\Action $action): void {
                abort_unless(! static::isTransporterPanel() && auth()->user()?->canUseAdminLogin(), 403);
                try {
                    $done = app(\App\Services\AdminSelfDriveCompletion::class)->completeQuick($record->id, $data, auth()->user());
                } catch (ValidationException $e) {
                    Notification::make()->title('Details check karein')
                        ->body(collect($e->errors())->flatten()->implode(' '))->danger()->persistent()->send();
                    $action->halt();
                    return;
                } catch (\Throwable $e) {
                    report($e);
                    Notification::make()->title('Booking was not completed')
                        ->body('Reopen the popup and check the current bill/payment. If the error continues, check the Laravel log.')
                        ->danger()->persistent()->send();
                    $action->halt();
                    return;
                }
                $invoice = \App\Services\StaffBookingWhatsApp::forBooking($done, 'invoice_ready')->value('status') ?? 'not queued';
                $review = \App\Services\StaffBookingWhatsApp::forBooking($done, 'review_request')->value('status') ?? 'not queued';
                Notification::make()->title('Booking completed')
                    ->body('Security refunded ₹'.number_format((float) (data_get($done->return_completion_audit, 'completion.security_refund.amount') ?? 0), 2)
                        .'. WhatsApp bill: '.$invoice.' · Review: '.$review.'. Delivery is confirmed by the provider webhook.')
                    ->success()->persistent()->send();
            });
    }

    public static function adminReturnAction(): Tables\Actions\Action
    {
        return Tables\Actions\Action::make('admin_return_bill')->label('End Trip & Bill')->color('warning')
            ->icon('heroicon-o-document-check')
            ->visible(fn (SelfDriveBooking $record) => ! static::isTransporterPanel()
                && auth()->user()?->canUseAdminLogin()
                && ! in_array($record->status, ['cancelled','rejected','failed'], true)
                && (! $record->final_bill_generated_at || (! $record->return_otp_verified_at && ! $record->return_admin_confirmed_at)))
            ->modalSubmitActionLabel('Confirm Return & Save Bill')
            ->form(static::returnOverrideForm())
            ->action(function (SelfDriveBooking $record, array $data, Tables\Actions\Action $action): void {
                abort_unless(! static::isTransporterPanel() && auth()->user()?->canUseAdminLogin(), 403);
                try {
                    if (blank($data['confirmation'] ?? null)) {
                        throw ValidationException::withMessages([
                            'confirmation' => 'Fill in the return details and check the final bill preview before saving.',
                        ]);
                    }

                    $data['reviewed'] = true;
                    $done = app(\App\Services\PartnerReturnCompletionService::class)->finish($record->id, $data, (int) auth()->id(), true);
                } catch (ValidationException $e) {
                    Notification::make()->title('Return could not be saved')
                        ->body(collect($e->errors())->flatten()->implode(' '))->danger()->persistent()->send();
                    $action->halt();
                } catch (\Throwable $e) {
                    report($e);
                    $message = 'Server error while saving return. Nothing was committed. Check the Laravel log for this attempt.';
                    Notification::make()->title('Return could not be saved')->body($message)->danger()->persistent()->send();
                    $action->halt();
                }
                Notification::make()->title($done->status === 'completed' ? 'Return approved, bill generated and trip completed'
                    : 'Return approved and bill generated; customer payment is pending')->success()->send();
            });
    }

    public static function syncPaymentFields(Get $get, Set $set): void
    {
        /*
         * Customer payable = GST-inclusive Rental Total + Refundable Security Deposit.
         * Security is collected separately from rental income, but it is part of the
         * amount that must be received before the booking can be fully paid/completed.
         */
        $payable = max(
            0,
            (float) ($get('final_amount') ?: 0)
            + (float) ($get('security_deposit') ?: 0)
        );

        $type = (string) ($get('payment_type') ?: 'advance');

        if ($type === 'full') {
            $paid = $payable;
            $advance = 0;
        } elseif ($type === 'custom') {
            $paid = min(
                $payable,
                max(0, (float) ($get('paid_amount') ?: 0))
            );
            $advance = 0;
        } else {
            $paid = min(500, $payable);
            $advance = $paid;
        }

        $set('advance_amount', round($advance, 2));
        $set('paid_amount', round($paid, 2));
        $set('remaining_amount', round(max(0, $payable - $paid), 2));
        $set(
            'payment_status',
            $paid <= 0
                ? 'pending'
                : ($paid < $payable ? 'partial' : 'paid')
        );
    }

    public static function paymentMethods(): array
    {
        return [
            'cash' => 'Cash',
            'upi' => 'UPI',
            'card' => 'Card',
            'bank_transfer' => 'Bank Transfer',
            'razorpay_link' => 'Razorpay Payment Link',
            'online' => 'Online / Razorpay',
        ];
    }

    public static function paymentStatuses(): array
    {
        return [
            'pending' => 'Pending',
            'partial' => 'Partial',
            'paid' => 'Paid',
            'refunded' => 'Refunded',
        ];
    }

    public static function statusOptions(): array
    {
        return [
            'pending' => 'Pending',
            'confirmed' => 'Confirmed',
            'running' => 'Running',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
        ];
    }

    private static function canViewTripFeedback(): bool
    {
        return ! static::isTransporterPanel() && auth()->user()?->canUseAdminLogin();
    }

    private static function selfDriveTripReviews(): QueryBuilder
    {
        return DB::table('trip_reviews')->where('trip_type', 'self_drive');
    }

    public static function workflowOptions(): array
    {
        return [
            'pending_vendor_confirmation' => 'Pending Vendor Confirmation',
            'documents_required' => 'Documents Required',
            'documents_under_verification' => 'Documents Under Verification',
            'documents_rejected' => 'Documents Rejected',
            'confirmed' => 'Confirmed',
            'pickup_otp_generated' => 'Pickup OTP Generated',
            'pickup_inspection_required' => 'Pickup Photos + Start KM Required',
            'running' => 'Running',
            'end_otp_generated' => 'End OTP Generated',
            'inspection_pending' => 'Inspection Pending',
            'final_bill_pending' => 'Final Bill Pending',
            'final_bill_generated' => 'Final Bill Generated',
            'completed' => 'Completed',
            'cancelled' => 'Cancelled',
        ];
    }

    public static function getRelations(): array
    {
        return [];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListSelfDriveBookings::route('/'),
            'create' => Pages\CreateSelfDriveBooking::route('/create'),
            'edit' => Pages\EditSelfDriveBooking::route('/{record}/edit'),
        ];
    }
}
