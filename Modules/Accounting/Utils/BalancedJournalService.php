<?php

namespace Modules\Accounting\Utils;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Entities\AccountingAccountsTransaction;

/**
 * Writes one balanced, source-linked journal at a time. When the source changes,
 * the previous journal is retained, reversed, and replaced atomically.
 */
class BalancedJournalService
{
    public function post($businessId, $sourceType, $sourceId, $purpose, $operationDate, $createdBy, array $lines, $note = null)
    {
        $lines = $this->normalizeLines($businessId, $lines);
        if (empty($lines)) {
            return null;
        }

        return DB::transaction(function () use ($businessId, $sourceType, $sourceId, $purpose, $operationDate, $createdBy, $lines, $note) {
            DB::table('accounting_journal_sources')->insertOrIgnore([
                'business_id' => $businessId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'purpose' => $purpose,
                'source_version' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            $source = DB::table('accounting_journal_sources')
                ->where('business_id', $businessId)
                ->where('source_type', $sourceType)
                ->where('source_id', $sourceId)
                ->where('purpose', $purpose)
                ->lockForUpdate()
                ->first();

            $previous = $source->current_mapping_id
                ? DB::table('accounting_acc_trans_mappings')->where('id', $source->current_mapping_id)->first()
                : null;

            if (! $previous) {
                $previous = $this->adoptLegacyLines($businessId, $sourceType, $sourceId, $purpose, $createdBy, $operationDate, $note);
                if ($previous) {
                    DB::table('accounting_journal_sources')->where('id', $source->id)->update([
                        'current_mapping_id' => $previous->id,
                        'source_version' => 1,
                        'updated_at' => now(),
                    ]);
                    $source->current_mapping_id = $previous->id;
                    $source->source_version = 1;
                }
            }

            if ($previous && $this->sameLines($previous->id, $lines)) {
                return $previous->id;
            }

            $version = (int) $source->source_version;
            if ($previous) {
                $oldLines = AccountingAccountsTransaction::where('acc_trans_mapping_id', $previous->id)->get();
                $reversal = [];
                foreach ($oldLines as $oldLine) {
                    $reversal[] = [
                        'accounting_account_id' => $oldLine->accounting_account_id,
                        'amount' => $oldLine->amount,
                        'type' => $oldLine->type === 'debit' ? 'credit' : 'debit',
                        'subledger_type' => $oldLine->subledger_type,
                        'subledger_id' => $oldLine->subledger_id,
                        'note' => 'Reversal of '.$previous->ref_no,
                    ];
                }
                $reversalId = $this->createJournal(
                    $businessId, $sourceType, $sourceId, $purpose.':reversal', ++$version,
                    $previous->id, $operationDate, $createdBy, $reversal,
                    trim('Reversal of '.$previous->ref_no.' '.(string) $note)
                );
            }

            $newVersion = $version + 1;
            $mappingId = $this->createJournal($businessId, $sourceType, $sourceId, $purpose, $newVersion, null, $operationDate, $createdBy, $lines, $note);

            DB::table('accounting_journal_sources')->where('id', $source->id)->update([
                'current_mapping_id' => $mappingId,
                'source_version' => $newVersion,
                'updated_at' => now(),
            ]);

            return $mappingId;
        });
    }

    public function remove($businessId, $sourceType, $sourceId, $purpose, $operationDate, $createdBy, $note = null)
    {
        return DB::transaction(function () use ($businessId, $sourceType, $sourceId, $purpose, $operationDate, $createdBy, $note) {
            DB::table('accounting_journal_sources')->insertOrIgnore([
                'business_id' => $businessId,
                'source_type' => $sourceType,
                'source_id' => $sourceId,
                'purpose' => $purpose,
                'source_version' => 0,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $source = DB::table('accounting_journal_sources')
                ->where('business_id', $businessId)->where('source_type', $sourceType)
                ->where('source_id', $sourceId)->where('purpose', $purpose)->lockForUpdate()->first();
            if (! $source) {
                return null;
            }

            if (! $source->current_mapping_id) {
                $legacy = $this->adoptLegacyLines($businessId, $sourceType, $sourceId, $purpose, $createdBy, $operationDate, $note);
                if (! $legacy) {
                    return null;
                }
                $source->current_mapping_id = $legacy->id;
                $source->source_version = 1;
                DB::table('accounting_journal_sources')->where('id', $source->id)->update([
                    'current_mapping_id' => $legacy->id,
                    'source_version' => 1,
                    'updated_at' => now(),
                ]);
            }

            $previous = DB::table('accounting_acc_trans_mappings')->where('id', $source->current_mapping_id)->first();
            $previousRef = $previous->ref_no;
            $lines = AccountingAccountsTransaction::where('acc_trans_mapping_id', $previous->id)->get()->map(function ($line) use ($previousRef) {
                return [
                    'accounting_account_id' => $line->accounting_account_id,
                    'amount' => $line->amount,
                    'type' => $line->type === 'debit' ? 'credit' : 'debit',
                    'subledger_type' => $line->subledger_type,
                    'subledger_id' => $line->subledger_id,
                    'note' => 'Reversal of '.$previousRef,
                ];
            })->all();

            if ($lines) {
                $this->createJournal($businessId, $sourceType, $sourceId, $purpose.':reversal', (int) $source->source_version + 1, $previous->id, $operationDate, $createdBy, $lines, trim('Source removed; reversal of '.$previous->ref_no.' '.(string) $note));
            }

            DB::table('accounting_journal_sources')->where('id', $source->id)->update([
                'current_mapping_id' => null,
                'source_version' => (int) $source->source_version + 1,
                'updated_at' => now(),
            ]);

            return $previous->id;
        });
    }

    protected function normalizeLines($businessId, array $lines)
    {
        $normalized = [];
        $debits = 0;
        $credits = 0;
        foreach ($lines as $line) {
            $accountId = (int) ($line['accounting_account_id'] ?? 0);
            $amount = round((float) ($line['amount'] ?? 0), 4, PHP_ROUND_HALF_UP);
            $type = strtolower((string) ($line['type'] ?? ''));
            if ($amount < 0 || ! in_array($type, ['debit', 'credit'], true)) {
                throw new \InvalidArgumentException('Journal lines require a non-negative amount and debit or credit type.');
            }
            if ($amount == 0.0) {
                continue;
            }

            $account = AccountingAccount::where('business_id', $businessId)->where('id', $accountId)->first();
            if (! $account || $account->status !== 'active' || $account->is_control_ledger) {
                throw new \DomainException('Journal posting requires an active posting ledger in the same business.');
            }

            $line['accounting_account_id'] = $accountId;
            $line['amount'] = number_format($amount, 4, '.', '');
            $line['type'] = $type;
            $normalized[] = $line;
            if ($type === 'debit') {
                $debits += (int) round($amount * 10000);
            } else {
                $credits += (int) round($amount * 10000);
            }
        }

        if (! $normalized || $debits !== $credits) {
            throw new \DomainException('Journal is not balanced. Debits must equal credits.');
        }

        return $normalized;
    }

    protected function sameLines($mappingId, array $lines)
    {
        $old = AccountingAccountsTransaction::where('acc_trans_mapping_id', $mappingId)->get()
            ->map(function ($line) {
                return implode('|', [$line->accounting_account_id, $line->type, number_format((float) $line->amount, 4, '.', ''), $line->subledger_type, $line->subledger_id]);
            })->sort()->values()->all();
        $new = collect($lines)->map(function ($line) {
            return implode('|', [$line['accounting_account_id'], $line['type'], number_format((float) $line['amount'], 4, '.', ''), $line['subledger_type'] ?? null, $line['subledger_id'] ?? null]);
        })->sort()->values()->all();

        return $old === $new;
    }

    protected function adoptLegacyLines($businessId, $sourceType, $sourceId, $purpose, $createdBy, $operationDate, $note)
    {
        $query = AccountingAccountsTransaction::whereNull('acc_trans_mapping_id');
        if ($sourceType === 'transaction_payment') {
            $query->where('transaction_payment_id', $sourceId);
        } else {
            $query->where('transaction_id', $sourceId);
        }
        $lines = $query->get();
        if ($lines->isEmpty()) {
            return null;
        }

        $debits = (int) round($lines->where('type', 'debit')->sum('amount') * 10000);
        $credits = (int) round($lines->where('type', 'credit')->sum('amount') * 10000);
        if ($debits !== $credits) {
            return null;
        }

        $id = $this->newHeader($businessId, $sourceType, $sourceId, $purpose.':legacy', 1, null, $operationDate, $createdBy, 'Adopted legacy mapping. '.$note);
        AccountingAccountsTransaction::whereIn('id', $lines->pluck('id'))->update(['acc_trans_mapping_id' => $id]);

        return DB::table('accounting_acc_trans_mappings')->where('id', $id)->first();
    }

    protected function createJournal($businessId, $sourceType, $sourceId, $purpose, $version, $reversalOf, $operationDate, $createdBy, array $lines, $note)
    {
        $lines = $this->normalizeLines($businessId, $lines);
        $mappingId = $this->newHeader($businessId, $sourceType, $sourceId, $purpose, $version, $reversalOf, $operationDate, $createdBy, $note);

        foreach ($lines as $line) {
            AccountingAccountsTransaction::create([
                'accounting_account_id' => $line['accounting_account_id'],
                'acc_trans_mapping_id' => $mappingId,
                'transaction_id' => $sourceType === 'transaction' ? $sourceId : null,
                'transaction_payment_id' => $sourceType === 'transaction_payment' ? $sourceId : null,
                'amount' => $line['amount'],
                'type' => $line['type'],
                'sub_type' => $sourceType,
                'map_type' => $purpose,
                'subledger_type' => $line['subledger_type'] ?? null,
                'subledger_id' => $line['subledger_id'] ?? null,
                'created_by' => $createdBy,
                'operation_date' => $operationDate,
                'note' => $line['note'] ?? $note,
            ]);
        }

        return $mappingId;
    }

    protected function newHeader($businessId, $sourceType, $sourceId, $purpose, $version, $reversalOf, $operationDate, $createdBy, $note)
    {
        $id = DB::table('accounting_acc_trans_mappings')->insertGetId([
            'business_id' => $businessId,
            'ref_no' => 'JE-'.strtoupper(Str::random(12)),
            'type' => 'journal_entry',
            'source_type' => $sourceType,
            'source_id' => $sourceId,
            'purpose' => $purpose,
            'source_version' => $version,
            'reversal_of_id' => $reversalOf,
            'created_by' => $createdBy,
            'operation_date' => Carbon::parse($operationDate)->toDateTimeString(),
            'note' => $note,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        DB::table('accounting_acc_trans_mappings')->where('id', $id)->update([
            'ref_no' => 'JE-'.Carbon::parse($operationDate)->format('Ymd').'-'.str_pad((string) $id, 8, '0', STR_PAD_LEFT),
        ]);

        return $id;
    }
}
