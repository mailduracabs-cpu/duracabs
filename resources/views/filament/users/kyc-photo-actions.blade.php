@php($formId = 'kyc-photo-'.md5($actionUrl))
<template x-teleport="body">
    <div hidden>
        <form id="{{ $formId }}-replace" method="POST" action="{{ $actionUrl }}" enctype="multipart/form-data">
            @csrf
            <input type="hidden" name="operation" value="replace">
        </form>
        @if ($hasPhoto)
            <form id="{{ $formId }}-delete" method="POST" action="{{ $actionUrl }}">
                @csrf
                <input type="hidden" name="operation" value="delete">
            </form>
        @endif
    </div>
</template>
<details class="mt-2 text-sm">
    <summary class="cursor-pointer font-semibold">{{ $hasPhoto ? 'Edit' : 'Upload' }}</summary>
    <div class="mt-2 space-y-2">
        <input form="{{ $formId }}-replace" type="file" name="photo" accept="image/jpeg,image/png,image/webp"
            aria-label="{{ $label }}" required style="display: block; width: 100%;">
        <button form="{{ $formId }}-replace" type="submit" class="font-semibold underline">Save photo</button>
    </div>
</details>
@if ($hasPhoto)
    <details class="mt-2 text-sm">
        <summary class="cursor-pointer font-semibold">Delete</summary>
        <div class="mt-2">
            <p>Remove this photo from the customer’s KYC?</p>
            <button form="{{ $formId }}-delete" type="submit" class="font-semibold underline">Confirm delete</button>
        </div>
    </details>
@endif
