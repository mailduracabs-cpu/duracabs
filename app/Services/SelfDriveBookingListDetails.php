<?php

namespace App\Services;

use App\Models\SelfDriveBooking;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;

class SelfDriveBookingListDetails
{
    public static function vehicle(SelfDriveBooking $booking): HtmlString
    {
        $car = $booking->vehicle;
        $profile = $booking->transporter ?: $car?->transporter;
        $vendor = self::first([$profile?->company_name, $profile?->contact_person, $profile?->user?->name, $car?->user?->name], 'Not assigned');
        $colour = self::first([$car?->car_color, $car?->color, $car?->vehicle_color], 'Not set');
        return new HtmlString('<span class="block">'.e((string) $car?->model_name).'</span>'
            .'<span class="block">Vendor: '.e($vendor).'</span>'
            .'<span class="block">Colour: '.e($colour).'</span>');
    }

    public static function staffName(?object $staff, ?string $snapshot, int $id): string
    {
        foreach ([$staff?->name, $snapshot] as $name) {
            $name = trim((string) $name);
            if ($name !== '' && preg_match('/\p{L}/u', $name)) return $name;
        }
        return 'Staff #'.$id;
    }

    public static function staff(SelfDriveBooking $booking): ?HtmlString
    {
        $creation = $booking->staffCreation;
        if (!$creation) return null;
        $person = $creation->staff;
        $name = self::staffName($person, $creation->staff_name, (int) $creation->staff_id);
        $phone = trim((string) ($person?->mobile ?? ''));
        if ($phone === '' && preg_match('/^\+?[\d\s-]{8,}$/', (string) $creation->staff_name)) {
            $phone = trim((string) $creation->staff_name);
        }
        return new HtmlString('<span class="block">Staff: '.e($name).'</span>'
            .'<span class="block">'.e(($phone ? $phone.' · ' : '').'#'.$creation->staff_id).'</span>');
    }

    public static function staffOptions(): array
    {
        $rows = DB::table('staff_booking_creations')->whereNotNull('self_drive_booking_id')
            ->selectRaw('staff_id, MAX(staff_name) AS staff_name')->groupBy('staff_id')->get();
        $people = User::query()->whereIn('id', $rows->pluck('staff_id'))->get()->keyBy('id');
        return $rows->mapWithKeys(fn ($row): array => [
            $row->staff_id => self::staffName($people->get($row->staff_id), $row->staff_name, (int) $row->staff_id).' (#'.$row->staff_id.')',
        ])->sort()->all();
    }

    private static function first(array $values, string $fallback): string
    {
        foreach ($values as $value) if (trim((string) $value) !== '') return trim((string) $value);
        return $fallback;
    }
}
