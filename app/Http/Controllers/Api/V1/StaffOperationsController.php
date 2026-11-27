<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Brand;
use App\Models\CustomerSearchActivity as Lead;
use App\Models\FleetManagement\TransporterProfile;
use App\Models\Order;
use App\Models\Price;
use App\Models\SelfDriveBooking;
use App\Models\Vehicle;
use App\Models\User;
use App\Services\SelfDriveAvailabilityService;
use App\Services\SelfDriveBookingService;
use App\Services\SelfDrivePricingService;
use App\Services\StaffAccess;
use App\Services\PartnerMarketplacePlaces;
use App\Services\RoundTripFareService;
use App\Services\StaffBookingPayments;
use App\Services\StaffBookingActivity;
use App\Services\StaffBookingEdits;
use App\Services\StaffBookingWhatsApp;
use App\Services\StaffInquiryFollowUps;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class StaffOperationsController extends Controller
{
    private const RIDES = ['one_way', 'return', 'local', 'airport'];

    public function leads(Request $request)
    {
        StaffAccess::user($request, StaffAccess::INQUIRIES);
        $query = Lead::query()->where(fn ($q) => $q->whereNotNull('user_id')->orWhereNotNull('mobile'));
        if ($request->boolean('due')) {
            $query->needsFollowUp()->orderBy('follow_up_at');
        }
        $rows = $query->latest('id')->paginate(25, [
            'id', 'user_id', 'customer_name', 'mobile', 'service_type', 'pickup_city', 'drop_city',
            'pickup_location', 'drop_location', 'start_datetime', 'end_datetime', 'lead_status',
            'follow_up_at', 'lead_notes', 'is_converted', 'booking_number',
        ]);
        $userContacts = User::query()->whereIn('id', $rows->pluck('user_id')->filter())->get(['id', 'name', 'mobile'])->keyBy('id');
        $latestFollowUps = DB::table('staff_lead_follow_ups')
            ->whereIn('id', DB::table('staff_lead_follow_ups')->whereIn('lead_id', $rows->pluck('id'))
                ->groupBy('lead_id')->selectRaw('MAX(id)'))
            ->get(['lead_id', 'staff_id', 'staff_name', 'created_at', 'note'])->keyBy('lead_id');
        $rows->through(function (Lead $lead) use ($userContacts, $latestFollowUps) {
            $item = $lead->toArray();
            $contact = $userContacts->get($lead->user_id);
            $item['mobile'] = $lead->mobile ?: $contact?->mobile;
            $item['customer_name'] = $lead->customer_name ?: $contact?->name;
            $item['start_datetime'] = $lead->start_datetime?->format('Y-m-d H:i');
            $item['end_datetime'] = $lead->end_datetime?->format('Y-m-d H:i');
            $item['last_follow_up'] = $latestFollowUps->get($lead->id);
            $item['follow_up_at'] = $lead->follow_up_at?->format('Y-m-d H:i');
            return $item;
        });
        return $this->ok($rows->toArray());
    }

    public function followUpHistory(Request $request, int $lead)
    {
        StaffAccess::user($request, StaffAccess::INQUIRIES);
        Lead::query()->findOrFail($lead);
        $items = StaffInquiryFollowUps::history($lead)
            ->paginate(25, ['staff_id', 'staff_name', 'status', 'note', 'follow_up_at', 'created_at']);
        return $this->ok($items->toArray());
    }

    public function followUp(Request $request, int $lead)
    {
        $actor = StaffAccess::user($request, StaffAccess::FOLLOW_UP);
        abort_unless(StaffAccess::allowed($actor, StaffAccess::INQUIRIES), 403);
        $data = $request->validate([
            'status' => ['required', Rule::in([Lead::LEAD_CONTACTED, Lead::LEAD_FOLLOW_UP, Lead::LEAD_LOST, Lead::LEAD_NOT_INTERESTED])],
            'note' => 'required|string|max:2000',
            'follow_up_at' => 'nullable|required_if:status,follow_up|date_format:Y-m-d H:i|after:now',
        ]);
        $row = StaffInquiryFollowUps::update(Lead::query()->findOrFail($lead), $actor, [
            'lead_status' => $data['status'],
            'lead_notes' => $data['note'],
            'follow_up_at' => $data['status'] === Lead::LEAD_FOLLOW_UP ? $data['follow_up_at'] : null,
            'last_activity_at' => now(),
        ], recordRepeated: true);

        return $this->ok(['id' => $row->id, 'status' => $row->lead_status]);
    }

    public function lookupCustomer(Request $request)
    {
        StaffAccess::user($request);
        $data = $request->validate(['mobile' => 'required|string|max:30']);
        $mobile = $this->customerMobile($data['mobile']);
        $matches = $this->accountNumberQuery($mobile)->get(['id', 'name', 'mobile', 'email', 'is_active']);
        $customers = $matches->filter(fn (User $user) => $user->isCustomer() && $user->isActiveAccount());
        abort_if($customers->isEmpty() && $matches->isNotEmpty(), 409,
            'This number is linked to an inactive customer or another account type. Check the account in Laravel Admin.');

        return $this->ok(['items' => $customers->map(function (User $user): array {
            $email = $user->email;
            [$local, $domain] = explode('@', (string) $email, 2) + ['', ''];

            return [
                'id' => $user->id, 'name' => $user->name, 'mobile' => $user->mobile,
                'email_hint' => $domain && $domain !== 'guest.duracabs.com'
                    ? Str::substr($local, 0, 1).'***@'.$domain : null,
            ];
        })->values()]);
    }

    private function customerMobile(string $value): string
    {
        $mobile = Lead::normalizeMobile($value);
        if (! preg_match('/^\+?[0-9 ()-]+$/', $value) || ! preg_match('/^[6-9]\d{9}$/', (string) $mobile)) {
            throw ValidationException::withMessages(['mobile' => 'Enter a valid 10-digit Indian mobile number.']);
        }

        return $mobile;
    }

    private function accountNumberQuery(string $mobile)
    {
        return User::query()->with('roles')
            ->whereIn('mobile', [$mobile, '91'.$mobile, '+91'.$mobile, '91 '.$mobile, '+91 '.$mobile, '0'.$mobile])
            ->orderBy('id');
    }

    public function account(Request $request, string $type)
    {
        $actor = StaffAccess::user($request);
        $vendor = $type === 'vendor';
        $role = $vendor ? User::ROLE_TRANSPORTER : User::ROLE_CUSTOMER;
        $data = $request->validate([
            'name' => 'required|string|max:100',
            'mobile' => ['required', 'string', $vendor ? 'regex:/^[6-9]\d{9}$/' : 'max:30'],
            'email' => 'nullable|email:rfc|max:150',
            'company' => 'nullable|string|max:120',
            'city' => [$vendor ? 'required' : 'nullable', 'string', 'max:120'],
        ]);

        $mobile = $vendor ? $data['mobile'] : $this->customerMobile($data['mobile']);
        $user = Cache::lock("staff-account:{$mobile}", 30)->block(5, fn () => DB::transaction(function () use ($data, $mobile, $role, $vendor, $actor, $type) {
            $matches = $this->accountNumberQuery($mobile)->lockForUpdate()->get();
            $eligible = $vendor ? $matches : $matches->filter(fn (User $user) => $user->isCustomer() && $user->isActiveAccount());
            abort_if($eligible->count() > 1, 409, 'Multiple customer accounts match this number. Search and select the correct account.');
            abort_if($eligible->isEmpty() && $matches->isNotEmpty(), 409,
                'This number is linked to an inactive customer or another account type. Check the account in Laravel Admin.');
            if ($user = $eligible->first()) {
                abort_unless($user->hasRole($role), 409, 'This number belongs to an account of a different type.');
                if ($vendor) {
                    abort_unless(TransporterProfile::query()->where('user_id', $user->id)->exists(), 409,
                        'The transporter account needs its profile linked in the admin panel.');
                }
                return $user;
            }
            $email = $data['email'] ?? "{$mobile}@".($vendor ? 'vendor' : 'guest').'.duracabs.com';
            abort_if(User::query()->where('email', $email)->exists(), 422, 'This email address already belongs to an account.');
            $user = User::query()->create([
                'name' => $data['name'], 'mobile' => $mobile, 'email' => $email,
                'password' => Str::random(48), 'is_active' => true,
            ]);
            $user->assignRole($role);
            if ($vendor) {
                TransporterProfile::query()->create([
                    'user_id' => $user->id, 'contact_person' => $user->name,
                    'mobile' => $mobile, 'city' => $data['city'], 'company_name' => $data['company'] ?? $user->name,
                    'partner_type' => TransporterProfile::TYPE_VENDOR,
                    'verification_status' => TransporterProfile::VERIFICATION_PENDING,
                ]);
            }
            DB::table('staff_account_creations')->insert([
                'user_id' => $user->id, 'staff_id' => $actor->id, 'staff_name' => $actor->name,
                'account_type' => $type, 'created_at' => now(),
            ]);
            return $user;
        }));

        return $this->ok(['id' => $user->id, 'name' => $user->name, 'mobile' => $user->mobile, 'created' => $user->wasRecentlyCreated]);
    }

    public function cities(Request $request)
    {
        StaffAccess::user($request, StaffAccess::WITH_DRIVER);
        return $this->ok(['items' => Brand::query()->where('is_active', 1)->orderBy('name')->get(['id', 'name'])]);
    }

    public function fares(Request $request)
    {
        StaffAccess::user($request, StaffAccess::WITH_DRIVER);
        $data = $request->validate($this->routeRules());
        $items = $this->fareQuery($data)->orderBy('price')->get()->map(fn (Price $price) => [
            'id' => $price->id, 'name' => $price->product->name,
            'category' => $price->category?->name, 'fare' => $price->price,
        ]);
        return $this->ok(['items' => $items]);
    }

    public function pickupPlaces(Request $request)
    {
        StaffAccess::user($request, StaffAccess::SELF_DRIVE);
        $data = $request->validate(['keyword' => 'required|string|min:2|max:100']);
        return $this->ok(['items' => PartnerMarketplacePlaces::suggestions($data['keyword'], citiesOnly: false)]);
    }

    public function roundTripFares(Request $request)
    {
        StaffAccess::user($request, StaffAccess::WITH_DRIVER);
        $data = $request->validate($this->routeRules() + $this->roundTripRules() + [
            'pickup_at' => 'required|date_format:Y-m-d H:i',
            'return_at' => 'required|date_format:Y-m-d H:i|after:pickup_at',
        ]);
        abort_unless($data['ride_type'] === 'return', 422, 'Select Round Trip.');
        $quote = RoundTripFareService::estimate($this->roundTripInput($data));
        abort_unless($quote['status'], 422, $quote['message']);

        return $this->ok(['items' => collect($quote['data']['vehicles'])->map(fn ($vehicle) => [
            'id' => $vehicle['id'], 'name' => $vehicle['name'], 'category' => null, 'fare' => $vehicle['grand_total'],
        ])->values(), 'trip_days' => $quote['data']['trip_days']]);
    }

    private function roundTripRules(): array
    {
        return [
            'stop_ids' => 'sometimes|prohibited_unless:ride_type,return|array|max:19',
            'stop_ids.*' => ['required', 'integer', 'distinct', Rule::exists('brands', 'id')->where('is_active', 1)],
            'fare_type' => 'nullable|prohibited_unless:ride_type,return|in:normal,all_inclusive',
        ];
    }

    private function roundTripInput(array $data): array
    {
        $ids = array_map('intval', [$data['pickup_id'], $data['drop_id'], ...($data['stop_ids'] ?? [])]);
        abort_if(count(array_unique($ids)) !== count($ids), 422, 'Choose different pickup and destination cities.');
        $names = Brand::query()->whereIn('id', $ids)->where('is_active', 1)->pluck('name', 'id');
        abort_unless($names->count() === count($ids), 422, 'One of the selected cities is unavailable.');
        $locations = array_map(fn ($id) => $names[$id], [...$ids, $ids[0]]);
        [$startDate, $startTime] = explode(' ', $data['pickup_at']);
        [$endDate, $endTime] = explode(' ', $data['return_at']);

        return [
            'locations' => $locations, 'start_date' => $startDate, 'start_time' => $startTime,
            'end_date' => $endDate, 'end_time' => $endTime,
            'fare_type' => $data['fare_type'] ?? 'all_inclusive',
        ];
    }

    public function bookings(Request $request)
    {
        $actor = StaffAccess::user($request);
        $filters = $this->recordFilters($request);
        $trip = $filters['trip'] ?? null;
        $legacySelfDrive = $this->isSelfDrive($request);
        $selfDrive = $trip === 'self_drive' || ($trip === null && $legacySelfDrive);
        $creations = $this->filterCreationDate($this->staffBookings($actor), $filters);

        if ($selfDrive) {
            $rows = $this->filteredBookings(true, $filters)->with('customer:id,name,mobile')
                ->whereIn('id', $creations->select('self_drive_booking_id'))
                ->latest('id')->paginate(25)->through(fn (SelfDriveBooking $booking) => [
                    'id' => $booking->id, 'source' => 'self_drive', 'number' => $booking->booking_no,
                    'name' => $booking->customer?->name, 'pickup' => $booking->pickup_location,
                    'date' => $booking->start_datetime?->format('Y-m-d H:i'),
                    'return_at' => $booking->end_datetime?->format('Y-m-d H:i'),
                    'total' => $booking->payableAmount(), 'payment_status' => $booking->payment_status, 'booking_status' => $booking->status,
                ]);

            return $this->ok($rows->toArray());
        }

        $rows = $this->filteredBookings(false, $filters)->with('user:id,name,mobile')
            ->whereIn('id', $creations->select('order_id'))
            ->latest('id')->paginate(25)->through(fn (Order $order) => [
                'id' => $order->id, 'number' => $order->booking_number, 'name' => $order->user?->name,
                'pickup' => $order->cityFrom, 'drop' => $order->cityTo, 'date' => $order->date,
                'total' => $order->grand_total, 'payment_status' => $order->payment_status, 'booking_status' => $order->status,
            ]);
        return $this->ok($rows->toArray());
    }

    private function recordFilters(Request $request): array
    {
        return $request->validate([
            'trip' => ['nullable', Rule::in([...self::RIDES, 'self_drive', 'with_driver'])],
            'booking_status' => 'nullable|in:successful,pending,cancelled',
            'from' => 'nullable|date_format:Y-m-d',
            'to' => 'nullable|date_format:Y-m-d|after_or_equal:from',
        ]);
    }

    private function filterCreationDate($query, array $filters)
    {
        return $query
            ->when($filters['from'] ?? null, fn ($q, $day) => $q->where('created_at', '>=', $day.' 00:00:00'))
            ->when($filters['to'] ?? null, fn ($q, $day) => $q->where('created_at', '<', CarbonImmutable::parse($day)->addDay()));
    }

    private function filteredBookings(bool $selfDrive, array $filters)
    {
        $query = $selfDrive ? SelfDriveBooking::query() : Order::query();
        $trip = $filters['trip'] ?? null;
        if (!$selfDrive && in_array($trip, self::RIDES, true)) {
            $query->where('ride_type', $trip);
        }
        $statuses = match ($filters['booking_status'] ?? null) {
            'successful' => $selfDrive
                ? ['confirmed', 'pickup_pending', 'running', 'return_pending', 'completed']
                : ['confirm', 'start', 'closed'],
            'pending' => $selfDrive ? ['pending', 'payment_pending'] : ['new', 'reconfirmation', 'modification'],
            'cancelled' => $selfDrive ? ['cancelled'] : ['cancelled', 'refund'],
            default => [],
        };
        return $statuses ? $query->whereIn('status', $statuses) : $query;
    }

    public function bookingDetails(Request $request, int $booking)
    {
        $actor = StaffAccess::user($request);
        $record = $this->ownedBooking($request, $actor, $booking);
        $permission = $record instanceof SelfDriveBooking ? StaffAccess::SELF_DRIVE : StaffAccess::WITH_DRIVER;
        $allowed = StaffAccess::allowed($actor, $permission);

        return $this->ok(StaffBookingEdits::details($record) + [
            'version' => StaffBookingEdits::version($record),
            'can_edit' => $allowed && StaffBookingEdits::canChangeTrip($record),
            'can_edit_notes' => $allowed && $record instanceof Order && in_array($record->status, ['new', 'pending', 'confirm'], true),
            'history' => StaffBookingActivity::entries($record),
            'can_notify' => $allowed,
            'status_actions' => $allowed ? $this->statusActions($record) : [],
            'booking_whatsapp_status' => StaffBookingWhatsApp::forBooking($record)->where('link_id', 0)->value('status'),
        ]);
    }

    private function statusActions(Order|SelfDriveBooking $booking): array
    {
        if ($booking instanceof SelfDriveBooking) {
            if ($booking->isTerminal() || $booking->isRunning() || $booking->isReturnPending()) {
                return [];
            }

            return in_array($booking->status, ['pending', 'payment_pending'], true)
                && $booking->booking_status !== 'pending_payment'
                ? ['confirmed', 'cancelled'] : ['cancelled'];
        }

        return match ($booking->status) {
            'new', 'pending', 'modification', 'reconfirmation' => ['confirmed', 'cancelled'],
            'confirm', 'confirmed' => ['cancelled'],
            default => [],
        };
    }

    public function updateBookingStatus(
        Request $request, int $booking, SelfDriveBookingService $rentals, StaffBookingPayments $payments,
    ) {
        $actor = StaffAccess::user($request);
        $record = $this->ownedBooking($request, $actor, $booking);
        $permission = $record instanceof SelfDriveBooking ? StaffAccess::SELF_DRIVE : StaffAccess::WITH_DRIVER;
        abort_unless(StaffAccess::allowed($actor, $permission), 403);
        $data = $request->validate([
            'status' => 'required|in:confirmed,cancelled',
            'reason' => 'nullable|required_if:status,cancelled|string|max:250',
            'version' => 'required|string|size:64',
        ]);

        $change = fn () => DB::transaction(function () use ($record, $actor, $data, $rentals, $payments): void {
            $locked = $record->newQuery()->lockForUpdate()->findOrFail($record->id);
            $this->checkEditVersion($locked, $data['version']);
            $target = $data['status'];
            abort_unless(in_array($target, $this->statusActions($locked), true), 409, 'This booking is not eligible for that status.');
            $before = StaffBookingEdits::details($locked);
            $reason = $data['reason'] ?? null;

            if ($target === 'cancelled') {
                $payments->closeActiveLinks($locked, $actor);
            }

            if ($locked instanceof SelfDriveBooking) {
                $result = $target === 'confirmed'
                    ? $rentals->vendorConfirm($locked->id)
                    : $rentals->cancel($locked->id, reason: $reason);
                abort_unless($result['status'], $result['code'] ?? 422, $result['message']);
            } else {
                $locked->update(['status' => $target === 'confirmed' ? 'confirm' : 'cancelled']);
            }
            StaffBookingEdits::record($locked, $actor, $before, $reason);
        });

        if ($data['status'] === 'cancelled') {
            $payments->withPaymentLock($record, $change);
        } else {
            $change();
        }

        return $this->bookingDetails($request, $booking);
    }

    public function updateBooking(Request $request, int $booking, SelfDriveBookingService $service)
    {
        $record = $this->ownedBooking($request, StaffAccess::user($request), $booking);
        return $record instanceof SelfDriveBooking
            ? $this->createSelfDriveBooking($request, $service, $record->id)
            : $this->createBooking($request, $record->id);
    }

    public function updateBookingNotes(Request $request, int $booking)
    {
        $actor = StaffAccess::user($request, StaffAccess::WITH_DRIVER);
        $data = $request->validate(['notes' => 'nullable|string|max:2000', 'version' => 'required|string|size:64']);
        abort_if($this->isSelfDrive($request), 422, 'Notes are available on With Driver bookings.');
        $this->ownedBooking($request, $actor, $booking);
        DB::transaction(function () use ($booking, $actor, $data): void {
            $order = Order::query()->lockForUpdate()->findOrFail($booking);
            abort_unless(in_array($order->status, ['new', 'pending', 'confirm'], true), 409, 'This booking is closed for edits.');
            $this->checkEditVersion($order, $data['version']);
            $before = StaffBookingEdits::details($order);
            $order->update(['notes' => $data['notes'] ?? null]);
            StaffBookingEdits::record($order, $actor, $before);
        });

        return $this->bookingDetails($request, $booking);
    }

    private function checkEditVersion(Order|SelfDriveBooking $booking, string $version): void
    {
        abort_unless(hash_equals(StaffBookingEdits::version($booking), $version), 409,
            'This booking changed. Reopen details to see the latest version.');
    }

    public function createBooking(Request $request, ?int $editId = null)
    {
        $actor = StaffAccess::user($request, StaffAccess::WITH_DRIVER);
        $data = $request->validate($this->routeRules() + $this->roundTripRules() + [
            'request_id' => 'required|uuid', 'version' => $editId ? 'required|string|size:64' : 'prohibited',
            'customer_id' => 'required|integer|exists:users,id',
            'lead_id' => 'nullable|integer',
            'price_id' => 'nullable|required_without:category_id|integer',
            'category_id' => 'nullable|prohibited_unless:ride_type,return|integer',
            'pickup_at' => 'required|date_format:Y-m-d H:i',
            'return_at' => 'nullable|required_if:ride_type,return|date_format:Y-m-d H:i|after:pickup_at',
            'pickup_address' => 'nullable|string|max:255',
            'drop_address' => 'nullable|string|max:255',
            'amount' => 'required|numeric|decimal:0,2|min:1|max:9999999',
            'fare_reason' => 'nullable|string|max:250',
            'notes' => 'nullable|string|max:2000',
        ]);
        $order = Cache::lock('staff-booking:'.$data['request_id'], 45)->block(5, fn () => DB::transaction(function () use ($actor, $data, $editId) {
            $editing = $editId ? Order::query()->lockForUpdate()->findOrFail($editId) : null;
            $before = null;
            if ($editing) {
                $this->checkEditVersion($editing, $data['version']);
                abort_unless(StaffBookingEdits::canChangeTrip($editing), 409, 'This booking has a payment link, payment or assignment.');
                $before = StaffBookingEdits::details($editing);
                abort_unless($before['ride_type'] === $data['ride_type'], 422, 'Keep the current trip type when editing.');
                abort_if(data_get($editing->extraOptions, 'customer_lead_id') && (int) $editing->user_id !== (int) $data['customer_id'], 422, 'The customer is linked to the source inquiry.');
            }
            $saved = DB::table('staff_booking_creations')->where('request_id', $data['request_id'])->first();
            if ($saved && !$editing) {
                abort_unless((int) $saved->staff_id === $actor->id, 404);
                abort_unless($saved->order_id, 409, 'This request belongs to a Self Drive booking.');
                return Order::query()->findOrFail($saved->order_id);
            }

            $customer = User::query()->findOrFail($data['customer_id']);
            abort_unless($customer->isCustomer() && $customer->isActiveAccount(), 422, 'Select an active customer.');
            if (isset($data['lead_id'])) {
                abort_unless(StaffAccess::allowed($actor, StaffAccess::INQUIRIES), 403);
            }
            $lead = !$editing && isset($data['lead_id']) ? Lead::query()->lockForUpdate()->findOrFail($data['lead_id']) : null;
            if ($lead) {
                abort_if($lead->is_converted, 409, 'This inquiry already has a booking.');
                $leadMobile = Lead::normalizeMobile($lead->mobile);
                abort_unless((int) $lead->user_id === $customer->id
                    || ($leadMobile !== null && $leadMobile === Lead::normalizeMobile($customer->mobile)),
                    422, 'Customer must match the inquiry.');
                abort_if(in_array($lead->service_type, [Lead::SERVICE_SELF_DRIVE, Lead::SERVICE_BIKE_RENTAL], true), 422, 'This inquiry uses the rental booking workflow.');
            }

            $pickup = CarbonImmutable::createFromFormat('Y-m-d H:i', $data['pickup_at']);
            $return = $data['ride_type'] === 'return' ? CarbonImmutable::createFromFormat('Y-m-d H:i', $data['return_at']) : null;
            $price = null;
            $quote = null;
            if (isset($data['category_id'])) {
                try {
                    $quote = RoundTripFareService::bookingQuote($this->roundTripInput($data) + ['category_id' => $data['category_id']]);
                } catch (\InvalidArgumentException $exception) {
                    abort(422, $exception->getMessage());
                }
                $calculated = $quote['grand_total'];
            } else {
                abort_if(!empty($data['stop_ids']), 422, 'Get a Round Trip quote for all selected stops.');
                $price = $this->fareQuery($data)->find($data['price_id']);
                abort_unless($price && $price->category, 422, 'The selected fare is unavailable. Pick a fare again.');
                $calculated = $price->price;
            }
            $amount = round((float) $data['amount'], 2);
            abort_if($amount !== round((float) $calculated, 2) && blank($data['fare_reason'] ?? null), 422, 'Enter a reason for changing the quoted fare.');
            $from = Brand::query()->findOrFail($data['pickup_id'])->name;
            $to = $data['ride_type'] === 'local' ? $from : Brand::query()->findOrFail($data['drop_id'])->name;
            $attributes = [
                'user_id' => $customer->id, 'ride_type' => $data['ride_type'], 'status' => 'new',
                'date' => $pickup->toDateString(), 'time' => $pickup->format('H:i:s'),
                'dateTo' => $return?->toDateString(), 'endTime' => $return?->format('H:i:s'),
                'cityFrom' => $from, 'cityTo' => $to, 'booking_from' => $data['pickup_address'] ?? $from,
                'booking_to' => $data['drop_address'] ?? $to, 'grand_total' => $amount, 'currency' => 'INR',
                'payment_status' => 'pending', 'payment_method' => 'razorpay',
                'productName' => $quote['name'] ?? $price->product->name, 'taxi_type' => $quote ? ($quote['slug'] ?? $quote['name']) : $price->category->slug,
                'notes' => $data['notes'] ?? null,
                'extraOptions' => [
                    'booking_source' => 'staff_app', 'customer_lead_id' => $lead?->id ?? data_get($editing?->extraOptions, 'customer_lead_id'),
                    'created_by_admin_id' => data_get($editing?->extraOptions, 'created_by_admin_id', $actor->id),
                    'created_by_admin_name' => data_get($editing?->extraOptions, 'created_by_admin_name', $actor->name),
                    'price_id' => $price?->id,
                    'calculated_amount' => $calculated, 'fare_override_reason' => $data['fare_reason'] ?? null,
                    'final_amount' => $amount, 'paid_amount' => 0, 'remaining_amount' => $amount,
                    ...($quote ? [
                        'category_id' => $quote['category_id'], 'locations' => $quote['locations'], 'trip_route' => $quote['locations'],
                        'trip_cities' => array_slice($quote['locations'], 1, -1), 'fare_type' => $quote['fare_type'],
                        'total_km' => $quote['total_km'], 'minimum_km' => $quote['minimum_km'],
                        'billable_km' => $quote['billable_km'], 'trip_days' => $quote['trip_days'],
                        'duration' => $quote['duration_text'], 'fare_breakup' => $quote['fare_breakup'],
                    ] : []),
                ],
            ];
            if ($editing) {
                unset($attributes['status'], $attributes['payment_status'], $attributes['payment_method']);
                $attributes['extraOptions'] = array_replace($editing->extraOptions ?? [], $attributes['extraOptions']);
                $editing->update($attributes);
                $order = $editing;
                $order->items()->delete();
            } else {
                $order = Order::query()->create($attributes);
            }
            if ($price) {
                $order->items()->create(['product_id' => $price->product_id, 'quantity' => 1,
                    'unit_ammount' => $amount, 'total_ammount' => $amount]);
            }
            if ($editing) {
                StaffBookingEdits::record($order, $actor, $before);
                return $order;
            }
            DB::table('staff_booking_creations')->insert([
                'order_id' => $order->id, 'lead_id' => $lead?->id, 'staff_id' => $actor->id, 'staff_name' => $actor->name,
                'request_id' => $data['request_id'], 'created_at' => now(),
            ]);
            if ($lead) {
                $lead->markConverted($order->ride_type, $order->id, $order->booking_number, $amount);
                $lead->update(['payment_status' => Lead::PAYMENT_NOT_STARTED]);
            }
            return $order;
        }));

        return $this->ok(['id' => $order->id, 'number' => $order->booking_number,
            ...(!$editId ? ['whatsapp_status' => app(StaffBookingWhatsApp::class)->send($order, $actor)] : []),
        ]);
    }

    public function selfDriveVehicles(Request $request, SelfDriveAvailabilityService $availability, SelfDrivePricingService $pricing)
    {
        $actor = StaffAccess::user($request, StaffAccess::SELF_DRIVE);
        $data = $request->validate($this->selfDriveDates() + ['pickup_place_id' => 'nullable|string|max:255', 'edit_booking_id' => 'nullable|integer']);
        try {
            [$start, $end] = $availability->dateRange($data, allowPast: true);
        } catch (\InvalidArgumentException $exception) {
            abort(422, $exception->getMessage());
        }
        $editId = $data['edit_booking_id'] ?? null;
        if ($editId) {
            $edit = $this->ownedBooking($request, $actor, $editId);
            abort_unless($edit instanceof SelfDriveBooking && StaffBookingEdits::canChangeTrip($edit), 409, 'This booking cannot be edited.');
            $data['exclude_booking_id'] = $edit->id;
        }
        $vehicleIds = null;
        if (isset($data['pickup_place_id'])) {
            $location = $this->selfDrivePickup($data['pickup_place_id']);
            $available = $availability->search($data + $location, allowPast: true);
            abort_unless($available['status'], $available['code'] ?? 422, $available['message']);
            $vehicleIds = collect($available['data']['vehicles'])->pluck('id');
        }
        $hours = max(1, (int) ceil($start->diffInMinutes($end) / 60));
        $vehicles = $availability->customerVisibleVehicleQuery()->with('transporter')
            ->when($vehicleIds !== null, fn ($query) => $query->whereKey($vehicleIds->all()))
            ->whereHas('transporter', fn ($query) => $query->where('status', true))
            ->availableForRentalPeriod($start, $end, $editId)
            ->where(fn ($query) => $query->whereNull('minimum_booking_hours')->orWhere('minimum_booking_hours', '<=', $hours))
            ->where(fn ($query) => $query->whereNull('maximum_booking_hours')->orWhere('maximum_booking_hours', '<=', 0)
                ->orWhere('maximum_booking_hours', '>=', $hours))
            ->orderBy('model_name')->get()
            ->map(function (Vehicle $vehicle) use ($pricing, $start, $end): ?array {
                try {
                    $quote = $pricing->calculate($vehicle, $start, $end);
                } catch (\InvalidArgumentException) {
                    return null;
                }
                if ($quote['payable_amount'] <= 0) {
                    return null;
                }
                return [
                    'id' => $vehicle->id, 'name' => $vehicle->model_name, 'city' => $vehicle->transporter?->city,
                    'rent' => $quote['rent'], 'security' => $quote['security_deposit'], 'total' => $quote['payable_amount'],
                ];
            })->filter()->values();

        return $this->ok(['items' => $vehicles]);
    }

    public function createSelfDriveBooking(Request $request, SelfDriveBookingService $service, ?int $editId = null)
    {
        $actor = StaffAccess::user($request, StaffAccess::SELF_DRIVE);
        $data = $request->validate($this->selfDriveDates() + [
            'request_id' => 'required|uuid', 'version' => $editId ? 'required|string|size:64' : 'prohibited', 'customer_id' => 'required|integer|exists:users,id',
            'lead_id' => 'nullable|integer', 'vehicle_id' => 'required|integer',
            'pickup_location' => 'nullable|required_without:pickup_place_id|string|max:255',
            'pickup_place_id' => 'nullable|string|max:255',
            'quoted_total' => 'required|numeric|decimal:0,2|min:1|max:9999999',
            'manual_rental_price' => 'nullable|numeric|decimal:0,2|min:1|max:9999999',
            'fare_reason' => 'nullable|required_with:manual_rental_price|string|max:250',
        ]);

        $booking = Cache::lock('staff-booking:'.$data['request_id'], 75)->block(5,
            fn () => DB::transaction(function () use ($actor, $data, $service, $editId): SelfDriveBooking {
                $editing = $editId ? SelfDriveBooking::query()->lockForUpdate()->findOrFail($editId) : null;
                $before = null;
                if ($editing) {
                    $this->checkEditVersion($editing, $data['version']);
                    abort_unless(StaffBookingEdits::canChangeTrip($editing), 409, 'This booking has a payment link or a payment.');
                    abort_if($editing->staffCreation?->lead_id && (int) $editing->customer_id !== (int) $data['customer_id'], 422, 'The customer is linked to the source inquiry.');
                    $before = StaffBookingEdits::details($editing);
                }
                $saved = DB::table('staff_booking_creations')->where('request_id', $data['request_id'])->first();
                if ($saved && !$editing) {
                    abort_unless((int) $saved->staff_id === $actor->id, 404);
                    abort_unless($saved->self_drive_booking_id, 409, 'This request belongs to a With Driver booking.');
                    return SelfDriveBooking::query()->findOrFail($saved->self_drive_booking_id);
                }

                $customer = User::query()->findOrFail($data['customer_id']);
                abort_unless($customer->isCustomer() && $customer->isActiveAccount(), 422, 'Select an active customer.');
                $lead = null;
                if (!$editing && isset($data['lead_id'])) {
                    abort_unless(StaffAccess::allowed($actor, StaffAccess::INQUIRIES), 403);
                    $lead = Lead::query()->lockForUpdate()->findOrFail($data['lead_id']);
                    abort_if($lead->is_converted, 409, 'This inquiry already has a booking.');
                    $mobile = Lead::normalizeMobile($lead->mobile);
                    abort_unless($lead->service_type === Lead::SERVICE_SELF_DRIVE
                        && ((int) $lead->user_id === $customer->id
                            || ($mobile !== null && $mobile === Lead::normalizeMobile($customer->mobile))),
                        422, 'Select the customer associated with this Self Drive inquiry.');
                }

                [$startDate, $startTime] = explode(' ', $data['start_datetime']);
                [$endDate, $endTime] = explode(' ', $data['end_datetime']);
                $location = isset($data['pickup_place_id'])
                    ? $this->selfDrivePickup($data['pickup_place_id'])
                    : ['pickup_location' => $data['pickup_location']];
                $result = $service->create($location + [
                    'start_date' => $startDate, 'start_time' => $startTime,
                    'end_date' => $endDate, 'end_time' => $endTime,
                    'vehicle_id' => $data['vehicle_id'],
                ], $customer, staffBooking: true, staffEdit: $editing);
                abort_unless($result['status'], $result['code'] ?? 422, $result['message'] ?? 'Unable to create booking.');

                $booking = SelfDriveBooking::query()->findOrFail($result['data']['id']);
                abort_unless((int) round($booking->payableAmount() * 100) === (int) round($data['quoted_total'] * 100),
                    409, 'The fare changed. Check vehicle availability again for the latest quote.');
                if (isset($data['manual_rental_price'])) {
                    $booking->forceFill([
                        'manual_price' => $data['manual_rental_price'],
                        'staff_fare_override_reason' => $data['fare_reason'],
                    ]);
                    $booking->syncPayment();
                    $booking->saveQuietly();
                }
                if ($editing) {
                    StaffBookingEdits::record($booking, $actor, $before);
                    return $booking;
                }
                DB::table('staff_booking_creations')->insert([
                    'self_drive_booking_id' => $booking->id, 'lead_id' => $lead?->id,
                    'staff_id' => $actor->id, 'staff_name' => $actor->name,
                    'request_id' => $data['request_id'], 'created_at' => now(),
                ]);
                if ($lead) {
                    $lead->markConverted(Lead::SERVICE_SELF_DRIVE, $booking->id, $booking->booking_no, $booking->payableAmount());
                    $lead->update(['payment_status' => Lead::PAYMENT_NOT_STARTED]);
                }
                return $booking;
            }));

        return $this->ok(['id' => $booking->id, 'number' => $booking->booking_no, 'source' => 'self_drive',
            ...(!$editId ? ['whatsapp_status' => app(StaffBookingWhatsApp::class)->send($booking, $actor)] : []),
        ]);
    }

    private function selfDrivePickup(string $placeId): array
    {
        $place = PartnerMarketplacePlaces::details($placeId);
        abort_if($place['latitude'] === null || $place['longitude'] === null, 422, 'Choose a pickup location with a valid map pin.');

        return ['pickup_location' => $place['label'], 'pickup_latitude' => $place['latitude'], 'pickup_longitude' => $place['longitude']];
    }

    private function selfDriveDates(): array
    {
        return [
            'start_datetime' => 'required|date_format:Y-m-d H:i',
            'end_datetime' => 'required|date_format:Y-m-d H:i|after:start_datetime',
        ];
    }

    public function report(Request $request)
    {
        abort_unless(StaffAccess::user($request)->isAdmin(), 403);
        $filters = $this->recordFilters($request);
        $trip = $filters['trip'] ?? null;
        $records = $this->filterCreationDate($this->staffBookings(StaffAccess::user($request)), $filters);
        {
            $records->where(function ($query) use ($trip, $filters): void {
                if ($trip !== 'self_drive') {
                    $query->whereIn('order_id', $this->filteredBookings(false, $filters)->select('id'));
                }
                if ($trip === null || $trip === 'self_drive') {
                    $query->orWhereIn('self_drive_booking_id', $this->filteredBookings(true, $filters)->select('id'));
                }
            });
        }
        $records = $records
            ->groupBy('staff_id')->selectRaw('staff_id, MAX(staff_name) AS staff_name, COUNT(*) AS booking_count')
            ->orderByDesc('booking_count')->get();
        return $this->ok(['items' => $records]);
    }

    public function paymentDetails(Request $request, int $booking, StaffBookingPayments $payments)
    {
        return $this->ok($payments->details($this->ownedBooking($request, $this->paymentActor($request), $booking)));
    }

    public function paymentLink(Request $request, int $booking, StaffBookingPayments $payments)
    {
        $actor = StaffAccess::user($request, StaffAccess::COLLECT);
        $data = $request->validate(['amount' => 'required|numeric|decimal:0,2|min:1|max:9999999']);
        $record = $this->ownedBooking($request, $actor, $booking);
        $payments->createLink($record, $actor, (int) round((float) $data['amount'] * 100));
        if ($link = $payments->activeWhatsAppLink($record->refresh())) {
            app(StaffBookingWhatsApp::class)->send($record, $actor, $link);
        }

        return $this->ok($payments->details($record));
    }

    public function sendBookingWhatsApp(Request $request, int $booking, StaffBookingPayments $payments, StaffBookingWhatsApp $whatsapp)
    {
        $actor = StaffAccess::user($request);
        $record = $this->ownedBooking($request, $actor, $booking);
        $data = $request->validate(['link_id' => 'nullable|integer|min:1']);
        $link = null;
        if (isset($data['link_id'])) {
            StaffAccess::user($request, StaffAccess::COLLECT);
            $link = $payments->verifiedWhatsAppLink($record, $data['link_id'], $actor);
            abort_unless($link, 409, 'Only an active unpaid payment link can be sent.');
        } else {
            StaffAccess::user($request, $record instanceof SelfDriveBooking ? StaffAccess::SELF_DRIVE : StaffAccess::WITH_DRIVER);
            abort_if(in_array($record->status, ['cancelled', 'rejected', 'failed'], true), 409, 'This booking is no longer active.');
        }
        return $this->ok(['whatsapp_status' => $whatsapp->send($record, $actor, $link, retry: true)]);
    }

    public function paymentRefresh(Request $request, int $booking, StaffBookingPayments $payments)
    {
        $actor = $this->paymentActor($request);
        return $this->ok($payments->refresh($this->ownedBooking($request, $actor, $booking), StaffAccess::allowed($actor, StaffAccess::REFUND), $actor));
    }

    public function refund(Request $request, int $booking, int $link, StaffBookingPayments $payments)
    {
        $actor = StaffAccess::user($request, StaffAccess::REFUND);
        $data = $request->validate([
            'request_id' => 'required|uuid', 'amount' => 'required|numeric|decimal:0,2|min:1|max:9999999',
            'reason' => 'required|string|max:255',
        ]);
        return $this->ok($payments->refund($this->ownedBooking($request, $actor, $booking), $actor, $link, $data));
    }

    private function paymentActor(Request $request): User
    {
        $actor = StaffAccess::user($request);
        abort_unless(StaffAccess::allowed($actor, StaffAccess::COLLECT) || StaffAccess::allowed($actor, StaffAccess::REFUND),
            403, 'Your staff role does not have payment access.');
        return $actor;
    }

    private function isSelfDrive(Request $request): bool
    {
        return ($request->validate(['source' => 'nullable|in:order,self_drive'])['source'] ?? 'order') === 'self_drive';
    }

    private function staffBookings(User $actor)
    {
        return DB::table('staff_booking_creations')
            ->where('staff_id', $actor->id);
    }

    private function ownedBooking(Request $request, User $actor, int $booking): Order|SelfDriveBooking
    {
        $selfDrive = $this->isSelfDrive($request);
        $column = $selfDrive ? 'self_drive_booking_id' : 'order_id';
        abort_unless($this->staffBookings($actor)->where($column, $booking)->exists(), 404);
        $model = $selfDrive ? SelfDriveBooking::class : Order::class;
        return $model::query()->findOrFail($booking);
    }

    private function routeRules(): array
    {
        return [
            'ride_type' => ['required', Rule::in(self::RIDES)],
            'pickup_id' => ['required', 'integer', Rule::exists('brands', 'id')->where('is_active', 1)],
            'drop_id' => ['nullable', 'required_unless:ride_type,local', 'integer', Rule::exists('brands', 'id')->where('is_active', 1)],
        ];
    }

    private function fareQuery(array $data)
    {
        $rides = $data['ride_type'] === 'return' ? ['return', 'round_trip'] : [$data['ride_type']];
        return Price::query()->with(['product', 'category'])->where('price', '>', 0)
            ->whereHas('product', fn ($q) => $q->withDriver()->active()->where('brand_id', $data['pickup_id'])
                ->whereIn('ride_type', $rides)
                ->when($data['ride_type'] !== 'local', fn ($q) => $q->where('booking_to', $data['drop_id'])));
    }

    private function ok(array $data)
    {
        return response()->json(['status' => true, 'data' => $data]);
    }
}
