<!doctype html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Booking communication history</title>
    <style>
        body { max-width: 820px; margin: 32px auto; padding: 0 16px; font: 16px system-ui, sans-serif; color: #162136; }
        article { padding: 12px 0; border-bottom: 1px solid #ddd; }
        p { white-space: pre-wrap; overflow-wrap: anywhere; }
        audio { display: block; max-width: 100%; margin-top: 8px; }
    </style>
</head>
<body>
    <h1>Communication history</h1>
    <p>Self Drive booking {{ $row->booking_no }}</p>
    <h2>Chat messages</h2>
    @forelse ($messages as $message)
        <article>
            <strong>{{ (int) $message->sender_id === (int) $row->customer_id ? 'Customer' : 'Vendor' }}</strong> · {{ $message->created_at }}
            <p>{{ $message->body }}</p>
        </article>
    @empty
        <p>No messages for this booking.</p>
    @endforelse
    {{ $messages->withQueryString()->links() }}
    <h2>Calls</h2>
    @forelse ($calls as $call)
        <article>
            <strong>{{ (int) $call->caller_id === (int) $row->customer_id ? 'Customer' : 'Vendor' }} called</strong> · {{ $call->created_at }}
            @if ($call->accepted_at)
                <div>Answered at {{ $call->accepted_at }}{{ $call->ended_at ? ' · Ended at ' . $call->ended_at : '' }}</div>
                <audio controls preload="none" src="{{ route('admin.self-drive.recording', ['booking' => $row->id, 'call' => $call->id], false) }}"></audio>
                <small>Playback is available after the recording finishes uploading.</small>
            @else
                <div>Not answered</div>
            @endif
        </article>
    @empty
        <p>No calls for this booking.</p>
    @endforelse
    {{ $calls->withQueryString()->links() }}
</body>
</html>
