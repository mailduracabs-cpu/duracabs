<div class="space-y-4">
    @foreach (['kyc_photo_notice', 'kyc_photo_error'] as $notice)
        @if (session($notice))
            <p role="status" class="text-sm font-semibold">{{ session($notice) }}</p>
        @endif
    @endforeach
    <dl class="space-y-2 text-sm">
        <div><dt class="font-semibold">Status</dt><dd>{{ $status }}</dd></div>
        <div><dt class="font-semibold">Source</dt><dd>{{ $source }}</dd></div>
        @foreach ($details as $label => $value)
            <div><dt class="font-semibold">{{ $label }}</dt><dd>{{ filled($value) ? $value : 'Unavailable' }}</dd></div>
        @endforeach
    </dl>

    @if (!empty($reviewHint))
        <p class="text-sm">{{ $reviewHint }}</p>
    @endif

    @if ($photos)
        <div style="display: flex; flex-wrap: wrap; gap: 16px;">
            @foreach ($photos as $label => $url)
                <figure style="width: min(240px, 100%); margin: 0;">
                    <figcaption class="mb-2 text-sm font-semibold">{{ $label }}</figcaption>
                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer"
                        aria-label="Open full-size {{ $label }}"
                        style="display: block; border: 1px solid #d1d5db; border-radius: 8px; overflow: hidden;">
                        <img src="{{ $url }}" alt="{{ $label }}" loading="lazy"
                            style="display: block; width: 100%; aspect-ratio: 85.6 / 54; object-fit: contain;">
                    </a>
                    <a href="{{ $url }}" target="_blank" rel="noopener noreferrer" class="text-sm underline">Open full size</a>
                    @if (isset($photoActions[$label]))
                        @include('filament.users.kyc-photo-actions', ['actionUrl' => $photoActions[$label], 'hasPhoto' => true])
                    @endif
                </figure>
            @endforeach
        </div>
    @else
        <p class="text-sm">No photos available.</p>
    @endif

    @if ($missingPhotos)
        <details>
            <summary class="cursor-pointer text-sm font-semibold">Upload missing photos</summary>
            @foreach ($missingPhotos as $label => $actionUrl)
                <div class="mt-2">
                    <p class="text-sm font-semibold">{{ $label }}</p>
                    @include('filament.users.kyc-photo-actions', ['actionUrl' => $actionUrl, 'hasPhoto' => false])
                </div>
            @endforeach
        </details>
    @endif

    @if ($source === 'DigiLocker' && $details === [])
        <p class="text-sm">Details appear after a successful live DigiLocker verification.</p>
    @endif
</div>
