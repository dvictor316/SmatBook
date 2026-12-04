<?php

namespace App\Services;

use App\Models\LedgerCorrectionProposal;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class LedgerCorrectionProposalService
{
    public function canManage(?User $user): bool
    {
        if (!$user) {
            return false;
        }

        return $user->isSuperAdmin()
            || $user->hasRole('administrator')
            || (method_exists($user, 'hasPermissionTo') && (
                $user->hasPermissionTo('accounting.manual_journal.edit')
                || $user->hasPermissionTo('accounting.chart_of_accounts.edit')
            ));
    }

    public function forReport(
        Collection $imbalancedEntries,
        int $companyId,
        ?User $user,
        array $activeBranch
    ): array {
        if (!Schema::hasTable('ledger_correction_proposals')) {
            return [
                'canManageLedgerCorrections' => false,
                'journalCorrectionProposals' => collect(),
                'recentLedgerCorrections' => collect(),
            ];
        }

        $canManage = $this->canManage($user) && $companyId > 0;
        $sourceKeys = [];

        if ($canManage) {
            foreach ($imbalancedEntries as $entry) {
                if (!$this->isEligible($entry)) {
                    continue;
                }

                $sourceKey = $this->sourceKey($entry, $companyId);
                $activeCorrection = LedgerCorrectionProposal::query()
                    ->where('company_id', $companyId)
                    ->where('source_transaction_id', (int) $entry->transaction_id)
                    ->where('branch_id', $entry->branch_id)
                    ->where('status', 'approved')
                    ->latest('approved_at')
                    ->first();

                if ($activeCorrection) {
                    $sourceKeys[] = $activeCorrection->source_key;
                    continue;
                }

                $sourceKeys[] = $sourceKey;

                LedgerCorrectionProposal::query()->firstOrCreate(
                    ['company_id' => $companyId, 'source_key' => $sourceKey],
                    [
                        'source_transaction_id' => (int) $entry->transaction_id,
                        'source_date' => $entry->transaction_date,
                        'source_reference' => $entry->reference,
                        'source_transaction_type' => Transaction::TYPE_JOURNAL,
                        'source_related_type' => $entry->related_type,
                        'source_related_id' => $entry->related_id,
                        'branch_id' => $entry->branch_id,
                        'branch_name' => $entry->branch_name,
                        'source_debit' => round((float) $entry->total_debit, 2),
                        'source_credit' => round((float) $entry->total_credit, 2),
                        'amount' => abs(round((float) $entry->total_debit - (float) $entry->total_credit, 2)),
                        'correction_side' => (float) $entry->total_debit > (float) $entry->total_credit
                            ? 'credit'
                            : 'debit',
                        'status' => 'pending',
                        'created_by' => $user->id,
                    ]
                );
            }
        }

        $proposals = $sourceKeys === []
            ? collect()
            : LedgerCorrectionProposal::query()
                ->where('company_id', $companyId)
                ->whereIn('source_key', array_values(array_unique($sourceKeys)))
                ->with('suspenseAccount')
                ->orderBy('id')
                ->get();

        $recentCorrections = $canManage
            ? LedgerCorrectionProposal::query()
                ->where('company_id', $companyId)
                ->where('status', 'approved')
                ->when(
                    ($activeBranch['scope'] ?? 'branch') !== 'all'
                        && trim((string) ($activeBranch['id'] ?? '')) !== '',
                    fn ($query) => $query->where('branch_id', trim((string) $activeBranch['id']))
                )
                ->when(
                    ($activeBranch['scope'] ?? 'branch') !== 'all'
                        && trim((string) ($activeBranch['id'] ?? '')) === ''
                        && trim((string) ($activeBranch['name'] ?? '')) !== '',
                    fn ($query) => $query->where('branch_name', trim((string) $activeBranch['name']))
                )
                ->with(['suspenseAccount', 'approvedBy'])
                ->latest('approved_at')
                ->limit(5)
                ->get()
            : collect();

        return [
            'canManageLedgerCorrections' => $canManage,
            'journalCorrectionProposals' => $proposals,
            'recentLedgerCorrections' => $recentCorrections,
        ];
    }

    public function isEligible(object $entry): bool
    {
        $reference = trim((string) ($entry->reference ?? ''));
        $hasRelatedIdentity = !empty($entry->related_type) && !empty($entry->related_id);
        $hasBranch = trim((string) ($entry->branch_id ?? '')) !== '';
        $amount = abs(round((float) $entry->total_debit - (float) $entry->total_credit, 2));

        return ($entry->transaction_type ?? null) === Transaction::TYPE_JOURNAL
            && ($reference !== '' || $hasRelatedIdentity)
            && $hasBranch
            && $amount >= 0.01;
    }

    public function sourceQuery(LedgerCorrectionProposal $proposal)
    {
        $query = Transaction::withoutGlobalScopes()
            ->whereNull('transactions.deleted_at')
            ->where('transactions.company_id', $proposal->company_id)
            ->whereDate('transactions.transaction_date', $proposal->source_date->toDateString())
            ->where('transactions.transaction_type', $proposal->source_transaction_type);

        if ($proposal->source_reference === null) {
            $query->whereNull('transactions.reference');
        } else {
            $query->where('transactions.reference', $proposal->source_reference);
        }

        if ($proposal->source_related_type === null) {
            $query->whereNull('transactions.related_type');
        } else {
            $query->where('transactions.related_type', $proposal->source_related_type);
        }

        if ($proposal->source_related_id === null) {
            $query->whereNull('transactions.related_id');
        } else {
            $query->where('transactions.related_id', $proposal->source_related_id);
        }

        if (Schema::hasColumn('transactions', 'branch_id')) {
            if ($proposal->branch_id === null) {
                $query->whereNull('transactions.branch_id');
            } else {
                $query->where('transactions.branch_id', $proposal->branch_id);
            }
        }
        return $query;
    }

    private function sourceKey(object $entry, int $companyId): string
    {
        return hash('sha256', json_encode([
            $companyId,
            (int) $entry->transaction_id,
            (string) $entry->transaction_date,
            $entry->reference,
            $entry->related_type,
            $entry->related_id,
            $entry->branch_id,
            round((float) $entry->total_debit, 2),
            round((float) $entry->total_credit, 2),
        ], JSON_THROW_ON_ERROR));
    }
}
