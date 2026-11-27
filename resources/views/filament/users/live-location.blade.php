<div wire:poll.15s="$refresh" class="space-y-3 text-sm">
    @php($location = \App\Filament\Support\CustomerAdminDetails::location($customer))
    @if ($location)
        <p class="font-semibold">{{ $location['live'] ? 'Live location' : 'Last shared location' }}</p>
        <p>{{ $location['booking'] ? 'Booking '.$location['booking'] : 'Customer shared from Profile' }}</p>
        <p>Last updated {{ $location['updated'] }}</p>
        <a href="{{ $location['map'] }}" target="_blank" rel="noopener noreferrer" class="underline">Open in Google Maps</a>
    @else
        <p>This customer is not currently sharing their location.</p>
    @endif
</div>
