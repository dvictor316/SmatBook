<?php

namespace App\Http\Controllers;

use App\Models\Account;
use App\Models\LedgerCorrectionProposal;
use App\Models\Transaction;
use App\Services\LedgerCorrectionProposalService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class LedgerCorrectionController extends Controller
{
    public function approve(
        Request $request,
        int $proposal,
        LedgerCorrectionProposalService $service
    ): RedirectResponse {
        $this->authorizeCorrection($request, $service);
        $companyId = $this->companyId($request);

        DB::transaction(function () use ($request, $proposal, $service, $companyId): void {
            $draft = $this->proposal($proposal, $companyId, true);
            if ($draft->status !== 'pending') {
                throw ValidationException::withMessages([
                    'proposal' => 'This correction is no longer awaiting approval.',
                ]);
            }

            $source = $service->sourceQuery($draft)->lockForUpdate()->get();
            $debit = round((float) $source->sum('debit'), 2);
            $credit = round((float) $source->sum('credit'), 2);
            $difference = round($debit - $credit, 2);
            $expectedDifference = round((float) $draft->source_debit - (float) $draft->source_credit, 2);

            if (!$source->contains('id', (int) $draft->source_transaction_id)
                || abs($difference) < 0.01
                || abs($difference - $expectedDifference) >= 0.01) {
                throw ValidationException::withMessages([
                    'proposal' => 'The source journal changed after this draft was created. Refresh the report and review the current posting before approving.',
                ]);
            }

            $side = $difference > 0 ? 'credit' : 'debit';
            $amount = abs($difference);
            if ($side !== $draft->correction_side || abs($amount - (float) $draft->amount) >= 0.01) {
                throw ValidationException::withMessages([
                    'proposal' => 'The proposed amount is no longer correct. Refresh the report before approving.',
                ]);
            }

            $account = $this->suspenseAccount($draft, $request);
            $correction = Transaction::create([
                'account_id' => $account->id,
                'company_id' => $companyId,
                'branch_id' => $draft->branch_id,
                'branch_name' => $draft->branch_name,
                'transaction_date' => $draft->source_date->toDateString(),
                'reference' => $draft->source_reference,
                'description' => sprintf(
                    'Admin-approved system balancing side for journal correction proposal #%d. Review and clear through the original source or a documented adjustment.',
                    $draft->id
                ),
                'debit' => $side === 'debit' ? $amount : 0,
                'credit' => $side === 'credit' ? $amount : 0,
                'transaction_type' => Transaction::TYPE_JOURNAL,
                'related_id' => $draft->source_related_id,
                'related_type' => $draft->source_related_type,
                'user_id' => $request->user()->id,
            ]);

            $draft->update([
                'status' => 'approved',
                'suspense_account_id' => $account->id,
                'correction_transaction_id' => $correction->id,
                'approved_by' => $request->user()->id,
                'approved_at' => now(),
            ]);
        });

        return back()->with('success', 'The approved balancing side was posted to the visible suspense account. Review the source entry and reverse this system correction before changing its original amounts.');
    }

    public function reject(Request $request, int $proposal, LedgerCorrectionProposalService $service): RedirectResponse
    {
        $this->authorizeCorrection($request, $service);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);
        DB::transaction(function () use ($request, $proposal, $data): void {
            $draft = $this->proposal($proposal, $this->companyId($request), true);

            if ($draft->status !== 'pending') {
                throw ValidationException::withMessages([
                    'proposal' => 'Only a pending correction can be rejected.',
                ]);
            }

            $draft->update([
                'status' => 'rejected',
                'rejected_by' => $request->user()->id,
                'rejected_at' => now(),
                'rejection_reason' => $data['reason'],
            ]);
        });

        return back()->with('success', 'The proposal was rejected. The original journal remains unchanged; review and correct its source entry.');
    }

    public function reverse(Request $request, int $proposal, LedgerCorrectionProposalService $service): RedirectResponse
    {
        $this->authorizeCorrection($request, $service);
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);
        $companyId = $this->companyId($request);

        DB::transaction(function () use ($request, $proposal, $companyId, $data): void {
            $draft = $this->proposal($proposal, $companyId, true);
            if ($draft->status !== 'approved' || !$draft->correction_transaction_id) {
                throw ValidationException::withMessages([
                    'proposal' => 'Only an active approved correction can be reversed.',
                ]);
            }

            $transaction = Transaction::withoutGlobalScopes()
                ->where('company_id', $companyId)
                ->whereKey($draft->correction_transaction_id)
                ->whereNull('deleted_at')
                ->lockForUpdate()
                ->firstOrFail();
            $transaction->delete();

            $draft->update([
                'status' => 'reversed',
                'reversed_by' => $request->user()->id,
                'reversed_at' => now(),
                'reversal_reason' => $data['reason'],
            ]);
        });

        return back()->with('success', 'The system balancing line was reversed and retained in the audit trail. The original journal is unchanged and its imbalance may appear again.');
    }

    private function authorizeCorrection(Request $request, LedgerCorrectionProposalService $service): void
    {
        abort_unless($service->canManage($request->user()), 403, 'Only an authorized accounting administrator can manage journal corrections.');
    }

    private function companyId(Request $request): int
    {
        $companyId = (int) (session('current_tenant_id') ?? $request->user()?->company_id ?? 0);
        abort_unless($companyId > 0, 403, 'Select a business workspace before managing journal corrections.');

        return $companyId;
    }

    private function proposal(int $id, int $companyId, bool $lock = false): LedgerCorrectionProposal
    {
        $query = LedgerCorrectionProposal::query()
            ->where('company_id', $companyId)
            ->whereKey($id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->firstOrFail();
    }

    private function suspenseAccount(LedgerCorrectionProposal $proposal, Request $request): Account
    {
        $creditSide = $proposal->correction_side === 'credit';
        $code = sprintf('SYS-SUSP-%s-%d', $creditSide ? 'CR' : 'DR', $proposal->company_id);
        $account = Account::withoutGlobalScopes()
            ->withTrashed()
            ->where('code', $code)
            ->first();

        if ($account) {
            $expectedType = $creditSide ? Account::TYPE_LIABILITY : Account::TYPE_ASSET;
            $expectedSubtype = $creditSide
                ? Account::SUBTYPE_CURRENT_LIABILITY
                : Account::SUBTYPE_CURRENT_ASSET;
            if ($account->trashed()
                || (int) $account->company_id !== (int) $proposal->company_id
                || $account->type !== $expectedType
                || $account->sub_type !== $expectedSubtype
                || !$account->is_active) {
                throw ValidationException::withMessages([
                    'proposal' => 'The system suspense account is unavailable or incorrectly classified. Resolve it in Chart of Accounts before approving.',
                ]);
            }

            return $account;
        }

        return Account::withoutGlobalScopes()->create([
            'code' => $code,
            'name' => $creditSide
                ? 'Unreconciled Posting Suspense - Credit'
                : 'Unreconciled Posting Suspense - Debit',
            'company_id' => $proposal->company_id,
            'user_id' => $request->user()->id,
            'branch_id' => null,
            'branch_name' => null,
            'type' => $creditSide ? Account::TYPE_LIABILITY : Account::TYPE_ASSET,
            'sub_type' => $creditSide ? Account::SUBTYPE_CURRENT_LIABILITY : Account::SUBTYPE_CURRENT_ASSET,
            'description' => 'System-managed temporary suspense account for an administrator-approved journal balancing line. Review and clear by correcting the source or posting a documented adjustment.',
            'opening_balance' => 0,
            'current_balance' => 0,
            'is_active' => true,
        ]);
    }
}
