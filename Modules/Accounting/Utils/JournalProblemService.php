<?php

namespace Modules\Accounting\Utils;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class JournalProblemService
{
    public function run($businessId, $sourceType, $sourceId, $sourceKind, $reference, callable $callback)
    {
        try {
            $result = DB::transaction($callback, 3);
            $this->resolve($businessId, $sourceType, $sourceId);
            return $result;
        } catch (\Throwable $exception) {
            $this->record($businessId, $sourceType, $sourceId, $sourceKind, $reference, $exception->getMessage());
            return null;
        }
    }

    public function record($businessId, $sourceType, $sourceId, $sourceKind, $reference, $reason)
    {
        Log::warning('Automatic accounting journal needs review.', [
            'business_id' => $businessId,
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'reference' => $reference,
            'reason' => $reason,
        ]);

        if (! Schema::hasTable('accounting_journal_problems')) {
            return;
        }

        $existing = DB::table('accounting_journal_problems')->where('business_id', $businessId)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)->first();
        $notifyAdmins = ! $existing || $existing->status !== 'open';
        $values = [
            'source_kind' => $sourceKind,
            'source_reference' => $reference,
            'reason' => mb_substr((string) $reason, 0, 6000),
            'status' => 'open',
            'attempts' => $existing ? (int) $existing->attempts + 1 : 1,
            'last_seen_at' => now(),
            'resolved_at' => null,
            'updated_at' => now(),
        ];
        if ($existing) {
            DB::table('accounting_journal_problems')->where('id', $existing->id)->update($values);
        } else {
            DB::table('accounting_journal_problems')->insert($values + [
                'business_id' => $businessId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'created_at' => now(),
            ]);
        }

        if ($notifyAdmins && Schema::hasTable('users')) {
            try {
                $notification = new \App\Notifications\AutomaticJournalProblemNotification([
                    'title' => 'Automatic journal needs review',
                    'business_id' => $businessId,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'source_kind' => $sourceKind,
                    'reference' => $reference,
                    'reason' => mb_substr((string) $reason, 0, 1000),
                ]);
                \App\User::where('business_id', $businessId)->get()->each(function ($user) use ($businessId, $notification) {
                    if ($user->hasRole('Admin#'.$businessId)) {
                        $user->notify($notification);
                    }
                });
            } catch (\Throwable $exception) {
                Log::warning('Could not send automatic journal problem notification.', [
                    'business_id' => $businessId,
                    'source_type' => $sourceType,
                    'source_id' => $sourceId,
                    'reason' => $exception->getMessage(),
                ]);
            }
        }
    }

    public function resolve($businessId, $sourceType, $sourceId)
    {
        if (! Schema::hasTable('accounting_journal_problems')) {
            return;
        }
        DB::table('accounting_journal_problems')->where('business_id', $businessId)
            ->where('source_type', $sourceType)->where('source_id', $sourceId)
            ->where('status', 'open')->update(['status' => 'resolved', 'resolved_at' => now(), 'updated_at' => now()]);
    }
}
