<div class="space-y-4">
    @forelse ($entries as $entry)
        <div class="rounded-lg border border-gray-200 p-4 dark:border-gray-700">
            <div class="font-semibold">{{ $entry['action'] }}</div>
            <div class="text-sm text-gray-600 dark:text-gray-300">
                {{ $entry['staff'] }} · {{ $entry['date'] }}
            </div>
            @if (isset($entry['amount']))
                <div class="text-sm">₹{{ number_format($entry['amount'] / 100, 2) }}</div>
            @endif
            @if (isset($entry['status']))
                <div class="text-sm">{{ $entry['status'] }}</div>
            @endif
            @if (filled($entry['reference'] ?? null))
                <div class="text-sm">Reference {{ $entry['reference'] }}</div>
            @endif
            @if (filled($entry['remarks'] ?? null))
                <div class="whitespace-pre-wrap text-sm">{{ $entry['remarks'] }}</div>
            @endif
        </div>
    @empty
        <p class="text-sm">No staff activity has been recorded.</p>
    @endforelse
</div>
