<?php

namespace App\Console\Commands;

use App\Models\Account;
use App\Models\Transaction;
use App\Support\LedgerService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class AuditAccountOpenings extends Command
{
    protected $signature = 'ledger:audit-openings
        {--all-companies : Preview every business}
        {--company= : Business ID}
        {--account= : Account ID}
        {--date= : Verified effective opening date}
        {--amount= : Verified signed opening amount}
        {--discard : Clear one incorrect saved opening without posting a journal}
        {--reason= : Evidence or reason for resolving the saved opening}
        {--apply : Post the opening for the selected account}';

    protected $description = 'Find account openings without journals and resolve one verified opening';

    public function handle(): int
    {
        $company = $this->option('company');
        $accountId = $this->option('account');
        $date = $this->option('date');
        $amount = $this->option('amount');
        $apply = $this->option('apply');
        $discard = $this->option('discard');
        $reason = trim((string) $this->option('reason'));
        $all = $this->option('all-companies');
        $validCompany = ctype_digit((string) $company) && (int) $company > 0;
        if (($all ? $company !== null : !$validCompany)
            || ($accountId !== null && (!$validCompany || !ctype_digit((string) $accountId) || !(int) $accountId))
            || ($apply && $discard)
            || (($apply || $discard) && (!$validCompany || !(int) $accountId
                || !preg_match('/^-?[0-9]+(?:\.[0-9]{1,2})?$/', (string) $amount)))
            || ($apply && Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d'])->fails())
            || (($apply || $discard) && ($reason === '' || mb_strlen($reason) > 500))
            || ($discard && $date !== null)) {
            $this->error('Use --all-companies or --company=ID. To resolve one opening, specify --account=ID --amount=AMOUNT --reason=EVIDENCE and either --apply --date=YYYY-MM-DD or --discard.');

            return self::FAILURE;
        }

        $candidates = Account::withoutGlobalScopes()
            ->whereNull('accounts.deleted_at')->where('accounts.company_id', '>', 0)
            ->whereRaw('ABS(accounts.opening_balance) >= 0.005')
            ->when($company, fn ($query) => $query->where('accounts.company_id', $company))
            ->when($accountId, fn ($query) => $query->where('accounts.id', $accountId))
            ->whereNotExists(fn ($query) => $query->selectRaw('1')->from('transactions')
                ->whereColumn('transactions.account_id', 'accounts.id')
                ->whereNull('transactions.deleted_at')
                ->where('transactions.transaction_type', Transaction::TYPE_OPENING_BALANCE)
                ->where('transactions.related_type', Account::class)
                ->whereColumn('transactions.related_id', 'accounts.id'));

        if ($apply || $discard) {
            return DB::transaction(function () use ($candidates, $date, $amount, $discard, $reason) {
                $account = $candidates->lockForUpdate()->first();
                if (!$account || !$this->canResolve($account)) {
                    $this->error('No eligible account opening. Check the existing journals before changing it.');

                    return self::FAILURE;
                }
                if (round((float) $account->opening_balance, 2) !== round((float) $amount, 2)) {
                    $this->error('The verified amount differs from the saved opening amount.');

                    return self::FAILURE;
                }

                if ($discard) {
                    $posted = Transaction::withoutGlobalScope('tenant')
                        ->where('company_id', $account->company_id)->where('account_id', $account->id)
                        ->selectRaw('COALESCE(SUM(debit - credit), 0) AS net')->first();
                    $balance = (float) $posted->net;
                    $account->forceFill([
                        'opening_balance' => 0,
                        'current_balance' => $account->isDebitAccount() ? $balance : -$balance,
                    ])->save();
                    Log::notice('Incorrect unposted account opening discarded by CLI.', [
                        'company_id' => $account->company_id,
                        'account_id' => $account->id,
                        'account_code' => $account->code,
                        'discarded_amount' => $amount,
                        'reason' => $reason,
                    ]);
                    $this->info("Cleared the saved opening for {$account->code} (account #{$account->id}). Posted transactions were preserved.");

                    return self::SUCCESS;
                }

                LedgerService::postAccountOpeningBalance($account, $date);
                $journal = Transaction::withoutGlobalScopes()->whereNull('deleted_at')
                    ->where('company_id', $account->company_id)->where('reference', 'OB-ACCT-'.$account->id)
                    ->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
                    ->where('related_type', Account::class)->where('related_id', $account->id)->get();
                if ($journal->count() !== 2 || abs((float) $journal->sum('debit') - abs((float) $amount)) >= 0.005
                    || abs((float) $journal->sum('credit') - abs((float) $amount)) >= 0.005
                    || !$journal->contains('account_id', $account->id)) {
                    throw new \RuntimeException('Opening journal was not created as a complete balanced pair.');
                }
                Log::notice('Verified account opening posted by CLI.', [
                    'company_id' => $account->company_id, 'account_id' => $account->id,
                    'amount' => $amount, 'date' => $date, 'evidence' => $reason,
                    'reference' => 'OB-ACCT-'.$account->id,
                ]);
                $this->info("Posted opening journal OB-ACCT-{$account->id} dated {$date}.");

                return self::SUCCESS;
            });
        }

        $rows = $candidates->orderBy('accounts.company_id')->orderBy('accounts.id')->get()->map(fn (Account $account) => [
            $account->company_id, $account->id, $account->code, $account->name,
            $account->branch_name ?: ($account->branch_id ?: 'Unassigned'),
            number_format((float) $account->opening_balance, 2), $account->created_at?->toDateString(),
            $this->canResolve($account) ? 'Verify opening amount and source' : 'Review existing opening history or account type',
        ]);
        $this->table(['Company', 'Account', 'Code', 'Name', 'Branch', 'Saved opening', 'Account created', 'Review'], $rows);

        return self::SUCCESS;
    }

    private function canResolve(Account $account): bool
    {
        return in_array($account->type, [Account::TYPE_ASSET, Account::TYPE_LIABILITY, Account::TYPE_EQUITY], true)
            && !Transaction::withoutGlobalScopes()->where('transaction_type', Transaction::TYPE_OPENING_BALANCE)
                ->where(fn ($query) => $query->where('account_id', $account->id)
                    ->orWhere('reference', 'OB-ACCT-'.$account->id)
                    ->orWhere(fn ($related) => $related->where('related_type', Account::class)->where('related_id', $account->id)))
                ->exists();
    }
}
