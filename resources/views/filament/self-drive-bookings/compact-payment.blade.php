@php
    $booking = $getRecord();
    $amount = static fn ($value): string => '₹'.number_format((float) $value, 2);
@endphp
<div class="dc-payment-summary">
    <div><strong>Rent</strong> {{ $amount(method_exists($booking, 'effectiveRentalAmount') ? $booking->effectiveRentalAmount() : $booking->final_amount) }}</div>
    <div>Security {{ $amount($booking->security_deposit) }}</div>
    <div>Paid {{ $amount($booking->paid_amount) }}</div>
    <div><strong>Balance {{ $amount($booking->remaining_amount) }}</strong></div>
    <div>{{ $booking->payment_type === 'advance' ? '₹500 Advance' : 'Full' }} · {{ ucfirst((string) $booking->payment_status) }}</div>
    @php($securitySummary = \App\Services\SelfDriveSecurityRefundService::summary($booking))
    @if ((float) $securitySummary['refunded'] > 0)
        <div>Security refunded {{ $amount($securitySummary['refunded']) }}</div>
        <div>Net retained {{ $amount(max(0, (float) $booking->paid_amount - (float) $securitySummary['refunded'])) }}</div>
    @endif
</div>
