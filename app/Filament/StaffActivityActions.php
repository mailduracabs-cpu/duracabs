<?php

namespace App\Filament;

use App\Models\CustomerSearchActivity as Lead;
use App\Models\Order;
use App\Models\SelfDriveBooking;
use App\Services\StaffBookingActivity;
use App\Services\StaffInquiryFollowUps;
use Filament\Tables\Actions\Action;
use Illuminate\Support\Str;

class StaffActivityActions
{
    public static function booking(): Action
    {
        return Action::make('staff_activity')->label('Staff activity')->icon('heroicon-o-clock')
            ->visible(fn () => auth()->user()?->isAdmin() === true)
            ->modalContent(function (Order|SelfDriveBooking $record) {
                abort_unless(auth()->user()?->isAdmin(), 403);
                return view('filament.staff.activity', ['entries' => StaffBookingActivity::entries($record)]);
            })
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }

    public static function inquiry(): Action
    {
        return Action::make('staff_follow_up_history')->label('Follow-up history')->icon('heroicon-o-clock')
            ->modalContent(fn (Lead $record) => view('filament.staff.activity', [
                'entries' => StaffInquiryFollowUps::history($record->id)->get()->map(fn ($row) => [
                    'action' => Str::headline($row->status), 'date' => $row->created_at,
                    'staff' => StaffBookingActivity::staffLabel($row->staff_id, $row->staff_name),
                    'remarks' => implode("\n", array_filter([
                        $row->note, $row->follow_up_at ? 'Next follow-up '.$row->follow_up_at : null,
                    ])),
                ]),
            ]))
            ->modalSubmitAction(false)
            ->modalCancelActionLabel('Close');
    }
}
