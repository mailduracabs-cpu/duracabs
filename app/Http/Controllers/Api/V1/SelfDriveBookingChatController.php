<?php

namespace App\Http\Controllers\Api\V1;

use App\Models\SelfDriveBooking;
use App\Services\CustomerSelfDriveHandover as Handover;
use App\Services\SelfDriveVoiceCall;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SelfDriveBookingChatController
{
    public function index(Request $request, int $booking)
    {
        [$row, $actor, $recipient] = $this->participants($request, $booking);
        $query = DB::table('self_drive_booking_messages')
            ->where('self_drive_booking_id', $row->id)
            ->where(fn ($pair) => $pair
                ->where(fn ($q) => $q->where('sender_id', $actor)->where('recipient_id', $recipient))
                ->orWhere(fn ($q) => $q->where('sender_id', $recipient)->where('recipient_id', $actor)));
        $before = (int) $request->query('before', 0);
        if ($before > 0) {
            $query->where('id', '<', $before);
        }
        $items = $query->orderByDesc('id')->limit(40)->get();
        return response()->json(['data' => [
            'call_available' => SelfDriveVoiceCall::configured(),
            'call' => $this->callState($row->id, $actor, $recipient),
            'messages' => $items->reverse()->values()->map(fn ($item) => [
                'id' => $item->id, 'body' => $item->body,
                'mine' => (int) $item->sender_id === $actor,
                'created_at' => $item->created_at,
            ]),
            'before' => $items->count() === 40 ? $items->last()->id : null,
        ]])->header('Cache-Control', 'private, no-store');
    }

    public function incoming(Request $request)
    {
        $actor = (int) $request->user()->id;
        $result = null;
        if (SelfDriveVoiceCall::configured()) {
            $ring = DB::table('self_drive_booking_calls')->where('recipient_id', $actor)
                ->whereNull('accepted_at')->whereNull('ended_at')
                ->where('created_at', '>', now()->subSeconds(60))->latest('id')->first();
            if ($ring) {
                try {
                    [, , $peer] = $this->participants($request, (int) $ring->self_drive_booking_id);
                    abort_unless((int) $ring->caller_id === $peer, 404);
                    $result = ['id' => $ring->id, 'booking_id' => $ring->self_drive_booking_id];
                } catch (\Symfony\Component\HttpKernel\Exception\HttpException | \Illuminate\Database\Eloquent\ModelNotFoundException) {
                    // A reassigned or cancelled booking cannot ring.
                }
            }
        }
        return response()->json(['data' => ['incoming' => $result]])->header('Cache-Control', 'private, no-store');
    }

    public function store(Request $request, int $booking)
    {
        $data = $request->validate(['body' => 'required|string|max:1000']);
        $body = trim($data['body']);
        if ($body === '' || Handover::containsContactDetails($body)) {
            throw ValidationException::withMessages(['body' => 'Please send a message without phone numbers, email addresses or contact links.']);
        }

        DB::transaction(function () use ($request, $booking, $body): void {
            [$row, $actor, $recipient] = $this->participants($request, $booking, true);
            DB::table('self_drive_booking_messages')->insert([
                'self_drive_booking_id' => $row->id,
                'sender_id' => $actor, 'recipient_id' => $recipient,
                'body' => $body, 'created_at' => now(),
            ]);
        }, 3);

        return response()->json(['message' => 'Message sent.'], 201);
    }

    public function call(Request $request, int $booking, SelfDriveVoiceCall $voice)
    {
        abort_unless(SelfDriveVoiceCall::configured(), 503, 'Recorded calls are not available.');
        $data = $request->validate([
            'action' => 'required|in:ring,answer,join,end',
            'call_id' => 'required_unless:action,ring|nullable|integer',
            'consent' => 'sometimes|boolean',
        ]);
        if (in_array($data['action'], ['ring', 'answer'], true)) {
            abort_unless($request->boolean('consent'), 422, 'Recording consent is required to continue.');
        }
        $payload = DB::transaction(function () use ($request, $booking, $data, $voice): array {
            [$row, $actor, $peer] = $this->participants($request, $booking, true);
            $query = DB::table('self_drive_booking_calls')->where('self_drive_booking_id', $row->id)
                ->where(fn ($pair) => $pair
                    ->where(fn ($q) => $q->where('caller_id', $actor)->where('recipient_id', $peer))
                    ->orWhere(fn ($q) => $q->where('caller_id', $peer)->where('recipient_id', $actor)));
            if ($data['action'] === 'ring') {
                abort_if($this->callState($row->id, $actor, $peer), 409, 'There is already a call for this booking.');
                $query->whereNull('ended_at')->update(['ended_at' => now()]);
                $id = DB::table('self_drive_booking_calls')->insertGetId([
                    'self_drive_booking_id' => $row->id, 'caller_id' => $actor,
                    'recipient_id' => $peer, 'room' => (string) Str::uuid(), 'created_at' => now(),
                ]);
                return ['id' => $id];
            }
            $call = $query->where('id', $data['call_id'])->whereNull('ended_at')->first();
            abort_unless($call, 404, 'This call has ended.');
            if ($data['action'] === 'end') {
                $query->update(['ended_at' => now()]);
                return ['ended' => true, 'close_room' => $call->accepted_at ? $call->room : null];
            }
            if ($data['action'] === 'answer' && ! $call->accepted_at) {
                abort_unless((int) $call->recipient_id === $actor
                    && Carbon::parse($call->created_at)->gt(now()->subSeconds(60)), 409, 'This call is no longer ringing.');
                try {
                    $voice->open($call->room);
                } catch (\Throwable) {
                    abort(503, 'Could not start a recorded call. Try again or use chat.');
                }
                $query->update(['accepted_at' => now()]);
                $call->accepted_at = now();
            }
            abort_unless($call->accepted_at && Carbon::parse($call->accepted_at)->gt(now()->subMinutes(30)), 409, 'This call has ended.');
            return $voice->connection($call->room, $actor === (int) $row->customer_id);
        });
        if ($room = ($payload['close_room'] ?? null)) {
            try {
                $voice->close($room);
            } catch (\Throwable) {
                // The room can still close when both apps disconnect.
            }
        }
        unset($payload['close_room']);
        return response()->json(['data' => $payload])->header('Cache-Control', 'private, no-store');
    }

    private function callState(int $booking, int $actor, int $peer): ?array
    {
        if (! SelfDriveVoiceCall::configured()) {
            return null;
        }
        $call = DB::table('self_drive_booking_calls')->where('self_drive_booking_id', $booking)
            ->whereNull('ended_at')
            ->where(fn ($pair) => $pair
                ->where(fn ($q) => $q->where('caller_id', $actor)->where('recipient_id', $peer))
                ->orWhere(fn ($q) => $q->where('caller_id', $peer)->where('recipient_id', $actor)))
            ->where(fn ($q) => $q->where('accepted_at', '>', now()->subMinutes(30))
                ->orWhere(fn ($ring) => $ring->whereNull('accepted_at')->where('created_at', '>', now()->subSeconds(60))))
            ->latest('id')->first();
        return $call ? ['id' => $call->id, 'incoming' => (int) $call->recipient_id === $actor,
            'accepted' => $call->accepted_at !== null] : null;
    }

    private function participants(Request $request, int $id, bool $lock = false): array
    {
        $query = SelfDriveBooking::query()->where('booking_type', 'car');
        $row = ($lock ? $query->lockForUpdate() : $query)->findOrFail($id);
        $actor = (int) $request->user()->id;
        $customer = (int) $row->customer_id;
        $host = (int) $row->transporter?->user_id;
        abort_unless($host > 0 && $customer > 0 && $host !== $customer && (
            ($actor === $customer && $request->user()->canUseCustomerLogin())
            || ($actor === $host && $request->user()->canUseTransporterLogin()
                && $request->user()->currentAccessToken()?->name === 'duracabs_partner_app'
                && $request->user()->tokenCan('partner:access'))
        ), 404);
        abort_unless(Handover::canChat($row, $row->customer), 403, 'Chat opens after booking and identity are approved.');
        return [$row, $actor, $actor === $customer ? $host : $customer];
    }
}
