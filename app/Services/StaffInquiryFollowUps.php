<?php

namespace App\Services;

use App\Models\CustomerSearchActivity as Lead;
use App\Models\User;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class StaffInquiryFollowUps
{
    public static function history(int $leadId): Builder
    {
        return DB::table('staff_lead_follow_ups')->where('lead_id', $leadId)->latest('id');
    }

    public static function update(Lead $lead, User $actor, array $changes, bool $recordRepeated = false): Lead
    {
        return DB::transaction(function () use ($lead, $actor, $changes, $recordRepeated): Lead {
            $current = Lead::query()->lockForUpdate()->findOrFail($lead->id);
            abort_if($recordRepeated && $current->is_converted, 409, 'This inquiry already has a booking.');
            $current->fill($changes)->save();
            if ($recordRepeated || $current->wasChanged(['lead_status', 'lead_notes', 'follow_up_at'])) {
                DB::table('staff_lead_follow_ups')->insert([
                    'lead_id' => $current->id, 'staff_id' => $actor->id, 'staff_name' => $actor->name,
                    'status' => $current->lead_status, 'note' => $current->lead_notes,
                    'follow_up_at' => $current->follow_up_at, 'created_at' => now(),
                ]);
            }
            return $current;
        });
    }
}
