<x-filament-panels::page>
    <style>
        .dc-booking-list .fi-ta-table { width:100%; table-layout:fixed; }
        .dc-booking-list .fi-ta-table th,
        .dc-booking-list .fi-ta-table td { padding:7px 5px !important; vertical-align:top; }
        .dc-booking-list .fi-ta-table th { font-size:11px; }
        .dc-booking-list .fi-ta-header-cell-label { white-space:normal; overflow-wrap:anywhere; }
        .dc-booking-list .fi-ta-table th > div { min-width:0; }
        .dc-booking-list .fi-ta-table .fi-ta-text-item-label,
        .dc-booking-list .fi-ta-table .fi-ta-text-item-description,
        .dc-booking-list .fi-ta-table .fi-ta-col-wrp,
        .dc-booking-list .fi-ta-table .fi-ta-text { white-space:normal !important; overflow-wrap:anywhere; font-size:11px; line-height:1.4; }
        .dc-booking-list .fi-ta-table th:first-child,
        .dc-booking-list .fi-ta-table td:first-child { width:28px; }
        .dc-booking-list .fi-ta-table th:last-child,
        .dc-booking-list .fi-ta-table td:last-child { width:88px; }
        .dc-booking-list .fi-ta-table .fi-input-wrp { min-width:0; max-width:100%; }
        .dc-booking-list .fi-ta-table select { font-size:11px; padding-left:5px; }
        .dc-booking-list .fi-ta-actions .fi-btn { border-radius:9px; padding:5px 8px; font-size:11px; }
        .dc-booking-list .fi-dropdown-panel { border-radius:14px; padding:5px; box-shadow:0 12px 35px #0f172a20; }
        .dc-booking-list .fi-dropdown-list-item { border:1px solid #e2e8f0; border-radius:9px; margin:3px 0; font-size:12px; }
        .dark .dc-booking-list .fi-dropdown-list-item { border-color:#475569; }
        .dc-booking-list .dc-payment-summary { font-size:11px; line-height:1.55; overflow-wrap:anywhere; }
        .dc-booking-list .dc-booking-running > td { background:#dcfce7 !important; }
        .dc-booking-list .dc-booking-cancelled > td { background:#fee2e2 !important; }
        .dc-booking-list .dc-booking-pending > td { background:#fef9c3 !important; }
        .dark .dc-booking-list .dc-booking-running > td { background:#14532d !important; }
        .dark .dc-booking-list .dc-booking-cancelled > td { background:#7f1d1d !important; }
        .dark .dc-booking-list .dc-booking-pending > td { background:#713f12 !important; }
        .dc-booking-shortcuts .fi-tabs { flex-wrap:wrap; gap:4px; border:1px solid #e2e8f0; padding:4px; border-radius:12px; }
        .dc-booking-shortcuts .fi-tabs-item { border-radius:9px; padding:6px 10px; font-size:12px; }
        .dark .dc-booking-shortcuts .fi-tabs { border-color:#475569; }
    </style>
    <div class="flex flex-wrap gap-3 text-xs" aria-label="Booking colour guide">
        <span>🟢 Running now</span><span>🔴 Cancelled</span><span>🟡 Pending</span>
    </div>
    <div class="dc-booking-shortcuts"><x-filament-panels::resources.tabs /></div>
    <div class="dc-booking-list">{{ $this->table }}</div>
</x-filament-panels::page>
