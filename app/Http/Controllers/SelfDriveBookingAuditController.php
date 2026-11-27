<?php

namespace App\Http\Controllers;

use App\Models\SelfDriveBooking;
use App\Services\SelfDriveVoiceCall;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class SelfDriveBookingAuditController
{
    public function show(Request $request, int $booking)
    {
        abort_unless($request->user()?->canUseAdminLogin(), 403);
        $row = SelfDriveBooking::query()->where('booking_type', 'car')->findOrFail($booking);
        $messages = DB::table('self_drive_booking_messages')->where('self_drive_booking_id', $row->id)
            ->latest('id')->paginate(50, ['*'], 'messages');
        $calls = DB::table('self_drive_booking_calls')->where('self_drive_booking_id', $row->id)
            ->latest('id')->paginate(25, ['*'], 'calls');
        return response()->view('filament.self-drive-bookings.communication-audit', compact('row', 'messages', 'calls'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function recording(Request $request, int $booking, int $call)
    {
        abort_unless($request->user()?->canUseAdminLogin(), 403);
        $row = DB::table('self_drive_booking_calls')->where('self_drive_booking_id', $booking)
            ->whereNotNull('accepted_at')->where('id', $call)->first();
        abort_unless($row && \Illuminate\Support\Str::isUuid($row->room), 404);
        $disk = Storage::disk(config('self_drive_voice.disk'));
        $path = SelfDriveVoiceCall::recordingPath($row->room);
        abort_unless($disk->exists($path), 404, 'Recording has not been uploaded yet or is unavailable.');
        return redirect()->away($disk->temporaryUrl($path, now()->addMinutes(3), [
            'ResponseContentType' => 'audio/mp4', 'ResponseCacheControl' => 'private, no-store',
        ]))->header('Cache-Control', 'private, no-store');
    }
}
