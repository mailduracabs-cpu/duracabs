<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\SelfDriveBooking;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;

final class CompletePendingSelfDriveBookings extends Command
{
    protected $signature = 'self-drive:complete-pending
        {--apply : Save the completion status for eligible bookings}';

    protected $description = 'Complete open Self Drive car bookings after verified return and full payment';

    public function handle(): int
    {
        $cutoff = now();
        $open = SelfDriveBooking::query()
            ->where(function (Builder $query): void {
                $query->where('booking_type', 'car')->orWhereNull('booking_type');
            })
            ->whereIn('status', [
                SelfDriveBooking::STATUS_PENDING,
                SelfDriveBooking::STATUS_CONFIRMED,
                SelfDriveBooking::STATUS_RUNNING,
                SelfDriveBooking::STATUS_RETURN_PENDING,
            ])
            ->where(function (Builder $query): void {
                $query->whereNull('booking_status')->orWhereNotIn('booking_status', [
                    SelfDriveBooking::STATUS_COMPLETED,
                    SelfDriveBooking::STATUS_CANCELLED,
                    SelfDriveBooking::STATUS_REJECTED,
                    SelfDriveBooking::STATUS_FAILED,
                ]);
            });

        $ready = (clone $open)
            ->where('trip_end_datetime', '<=', $cutoff)
            ->whereNotNull('final_bill_generated_at')
            ->where('payment_status', 'paid')
            ->where('remaining_amount', '<=', 0.009)
            ->where(function (Builder $query): void {
                $query->whereNotNull('return_otp_verified_at')
                    ->orWhere(function (Builder $query): void {
                        $query->whereNotNull('return_admin_confirmed_at')
                            ->where('return_admin_confirmed_by', '>', 0)
                            ->whereRaw("TRIM(return_admin_reason) <> ''");
                    });
            });

        if (! $this->option('apply')) {
            $overdue = (clone $open)->where('end_datetime', '<=', $cutoff);
            $readyOverdue = (clone $ready)->where('end_datetime', '<=', $cutoff);

            $this->line('Ready to complete: '.$ready->count());
            $waiting = $overdue->whereNotIn('id', $readyOverdue->select('id')->toBase())
                ->selectRaw('status, COUNT(*) AS total')
                ->groupBy('status')
                ->orderBy('status')
                ->toBase()
                ->get();
            $this->line('Past scheduled end and awaiting checks: '.$waiting->sum('total'));
            foreach ($waiting as $group) {
                $this->line('  '.$group->status.': '.$group->total);
            }
            $this->line('Preview only. Use --apply to save status changes.');

            return self::SUCCESS;
        }

        $completed = 0;
        $connection = $open->getModel()->getConnection();

        foreach ((clone $ready)->select('id')->lazyById(100) as $candidate) {
            $saved = $connection->transaction(function () use ($ready, $candidate): bool {
                $booking = (clone $ready)->whereKey($candidate->getKey())->lockForUpdate()->first();
                if ($booking === null) {
                    return false;
                }

                $booking->status = SelfDriveBooking::STATUS_COMPLETED;
                $booking->booking_status = SelfDriveBooking::STATUS_COMPLETED;
                $booking->settlement_status = SelfDriveBooking::SETTLEMENT_COMPLETED;
                $booking->completed_at ??= now();

                return $booking->save();
            });

            $completed += (int) $saved;
        }

        $this->line('Completed bookings: '.$completed);

        return self::SUCCESS;
    }
}
