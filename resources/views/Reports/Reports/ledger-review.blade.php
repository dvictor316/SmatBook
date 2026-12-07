@php
    $issues = $imbalancedEntries ?? collect();
    $unmapped = $unmappedPostings ?? collect();
    $correctionProposals = $journalCorrectionProposals ?? collect();
    $canManageCorrections = $canManageLedgerCorrections ?? false;
    $unpostedOpenings = $unpostedOpeningAccounts ?? collect();
    $recentCorrections = ($recentLedgerCorrections ?? collect())
        ->reject(fn ($correction) => $correctionProposals->contains('id', $correction->id))
        ->values();
    $negativeInventory = $negativeInventoryAccounts ?? collect();
    $unplaced = $unplacedAccounts ?? collect();
    $ledgerGap = abs((float) ($ledgerDifference ?? 0));
    $statementGap = abs((float) ($statementDifference ?? 0));
    $hasInventoryValue = isset($inventoryStockValue) && $inventoryStockValue !== null;
    $inventoryDifference = $hasInventoryValue
        ? abs((float) ($inventoryLedgerBalance ?? 0) - (float) $inventoryStockValue)
        : 0;
    $inventoryNeedsReview = $negativeInventory->isNotEmpty()
        || ($hasInventoryValue && $inventoryDifference >= 0.01);
    $ledgerNeedsReview = $ledgerGap >= 0.01 || $issues->isNotEmpty();
    $reportBalanced = ($isBalanced ?? ($ledgerGap < 0.01 && $statementGap < 0.01))
        && $ledgerGap < 0.01
        && $statementGap < 0.01
        && $issues->isEmpty()
        && $unmapped->isEmpty();
    $correctionNeedsReview = $correctionProposals->contains(
        fn ($proposal) => in_array($proposal->status, ['pending', 'rejected', 'reversed'], true)
    );
    $hasUnresolvedReview = !$reportBalanced
        || $inventoryNeedsReview
        || $unplaced->isNotEmpty()
        || $unpostedOpenings->isNotEmpty()
        || $correctionNeedsReview;
    $pendingCorrection = $correctionProposals->firstWhere('status', 'pending');
    $alreadyApprovedCorrection = $correctionProposals->firstWhere('status', 'approved');
    $reportTitle = $reportTitle ?? 'Report';
    $panelTone = !$reportBalanced || $correctionNeedsReview
        ? 'alert-warning'
        : ($hasUnresolvedReview ? 'alert-info' : 'alert-success');
@endphp

@if($hasUnresolvedReview || $recentCorrections->isNotEmpty())
<section class="alert {{ $panelTone }} no-print mb-3" data-testid="financial-review-panel">
    <div class="fw-semibold">
        @if($ledgerNeedsReview)
            Ledger imbalance detected.
        @elseif($reportBalanced && $hasUnresolvedReview)
            {{ $reportTitle }} is mathematically balanced, but reconciliation needs review.
        @elseif($reportBalanced)
            {{ $reportTitle }} totals are balanced.
        @else
            {{ $reportTitle }} needs review.
        @endif
    </div>

    <div class="small mt-1">
        @if($ledgerNeedsReview)
            @if($ledgerGap >= 0.01)
                Ledger difference {{ $formatAmount($ledgerGap) }}.
            @else
                Individual posting differences need review, although total debits and credits agree.
            @endif
        @elseif($reportBalanced)
            @if($reportTitle === 'Balance Sheet')
                Assets equal liabilities plus equity. Debits and credits agree.
            @else
                Debits and credits agree.
            @endif
        @elseif($statementGap >= 0.01)
            Statement difference {{ $formatAmount($statementGap) }}.
        @endif
        @if($inventoryNeedsReview)
            <span class="ms-2">Inventory subledger variance
                @if($hasInventoryValue)
                    {{ $formatAmount($inventoryDifference) }}
                @else
                    requires review
                @endif
            </span>
        @endif
        @if($unmapped->isNotEmpty())
            <span class="ms-2">{{ $unmapped->count() }} posting account assignment(s) need review.</span>
        @endif
        @if($unplaced->isNotEmpty())
            <span class="ms-2">{{ $unplaced->count() }} account classification(s) need review.</span>
        @endif
        @if($unpostedOpenings->isNotEmpty())
            <span class="ms-2">{{ $unpostedOpenings->count() }} saved opening balance(s) are not posted.</span>
        @endif
    </div>

    @if($pendingCorrection)
        <div class="small mt-2">
            <strong>Administrator action required:</strong>
            Proposed {{ strtoupper($pendingCorrection->correction_side) }}
            {{ $formatAmount($pendingCorrection->amount) }} to suspense; awaiting admin approval.
        </div>
    @elseif($alreadyApprovedCorrection)
        <div class="small mt-2">
            A system correction is active for this source. Reverse it before editing the original posting.
        </div>
    @elseif($recentCorrections->isNotEmpty())
        @php
            $latestCorrection = $recentCorrections->first();
        @endphp
        <div class="small mt-2">
            Latest system correction: {{ strtoupper($latestCorrection->correction_side) }}
            {{ $formatAmount($latestCorrection->amount) }} to
            {{ $latestCorrection->suspenseAccount?->name ?? 'suspense' }}.
        </div>
    @endif

    @if($issues->isNotEmpty() || $unmapped->isNotEmpty() || $inventoryNeedsReview || $unplaced->isNotEmpty() || $unpostedOpenings->isNotEmpty() || $correctionProposals->isNotEmpty() || $recentCorrections->isNotEmpty() || $statementGap >= 0.01)
        <details class="small mt-2">
            <summary class="fw-semibold">Admin steps to clear flagged items</summary>
            <div class="mt-2">
                <ol class="mb-3 ps-3">
                    @if($ledgerNeedsReview)
                        <li>
                            Open the linked posting in <a href="{{ route('general-ledger', $ledgerContext) }}">General Ledger</a>,
                            identify its source, and correct the original entry. For a manual journal, use
                            <a href="{{ route('manual-journal') }}">Manual Journal</a>. Reopen this report to confirm.
                        </li>
                    @endif
                    @if($statementGap >= 0.01 || $unplaced->isNotEmpty())
                        <li>
                            In <a href="{{ route('chart-of-accounts') }}">Chart of Accounts</a>, correct the affected account's
                            type or financial-statement classification, then check the report again.
                        </li>
                    @endif
                    @if($inventoryNeedsReview)
                        <li>
                            Compare the same date and branch in <a href="{{ route('reports.stock-valuation') }}">Stock Valuation</a>.
                            Correct the source transaction in <a href="{{ route('inventory.Products') }}">Inventory</a>,
                            <a href="{{ route('purchases.create') }}">Purchases</a>, or the relevant
                            <a href="{{ route('purchase-returns.create') }}">purchase return</a> /
                            <a href="{{ route('reports.create-sales-return') }}">sales return</a>. Use a journal only for a verified stock count.
                        </li>
                    @endif
                    @if($unpostedOpenings->isNotEmpty())
                        <li>
                            Verify each saved opening amount against approved records. Then use
                            <a href="{{ route('manual-journal') }}">Manual Journal</a> to post it once to the correct account
                            and opening-equity account; rerun the report to confirm it is included.
                        </li>
                    @endif
                    @if($unmapped->isNotEmpty())
                        <li>
                            Open <a href="{{ route('general-ledger', $ledgerContext + ['account_issue' => 'unmapped']) }}">the unmapped-postings list</a>,
                            identify each source document, and assign the correct account at its source. Use
                            <a href="{{ route('chart-of-accounts') }}">Chart of Accounts</a> if the account setup itself needs correction.
                        </li>
                    @endif
                    @foreach($correctionProposals as $proposal)
                        @if($proposal->status === 'pending')
                            <li>Review the correction proposal below and its source; approve only if accurate, otherwise reject it with a reason and correct the original entry.</li>
                        @elseif($proposal->status === 'approved')
                            <li>Before editing a source with an active system correction, reverse that correction below and provide a reason.</li>
                        @else
                            <li>The proposal is {{ $proposal->status }}; correct the original source entry, then rerun the report.</li>
                        @endif
                    @endforeach
                </ol>
                <div class="border-top pt-2 mb-2 fw-semibold">Flag details and available controls</div>
                @if($ledgerNeedsReview)
                    <p class="mb-2">
                        Total debit {{ $formatAmount($ledgerDebits ?? 0) }} ·
                        Total credit {{ $formatAmount($ledgerCredits ?? 0) }} ·
                        Net difference {{ $formatAmount($ledgerGap) }}.
                    </p>
                    @if($issues->isNotEmpty())
                        <ul class="mb-2 ps-3">
                            @foreach($issues as $entry)
                                @php
                                    $entryDate = $entry->transaction_date?->toDateString();
                                    $source = array_filter([
                                        'reference' => $entry->reference,
                                        'transaction_type' => $entry->transaction_type,
                                        'source_id' => $entry->related_type ? $entry->related_id : null,
                                        'source_type' => $entry->related_id ? $entry->related_type : null,
                                        'posting_branch_id' => $entry->transaction_type !== \App\Models\Transaction::TYPE_OPENING_BALANCE
                                            ? ($entry->branch_id ?? null) : null,
                                        'entry_id' => !$entry->reference && !$entry->related_id ? $entry->transaction_id : null,
                                        'start_date' => $entryDate,
                                        'end_date' => $entryDate,
                                    ], fn ($value) => $value !== null && $value !== '');
                                    $sourceUrl = route('general-ledger', array_merge($ledgerContext, $source));
                                @endphp
                                <li>
                                    <a href="{{ $sourceUrl }}">{{ $entry->reference ?: 'Posting #'.$entry->transaction_id }}</a>
                                    · {{ $entryDate }}
                                    · {{ $entry->transaction_type ?: 'Entry' }}
                                    · Difference {{ $formatAmount(abs((float) $entry->total_debit - (float) $entry->total_credit)) }}
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <div class="mb-2">
                        <a href="{{ route('general-ledger', $ledgerContext) }}">Open General Ledger</a>
                        · <a href="{{ route('manual-journal') }}">Open Manual Journal</a>
                    </div>
                @endif

                @if($statementGap >= 0.01)
                    <p class="mb-2">
                        Accounting equation difference: {{ $formatAmount($statementGap) }}.
                        Review account classifications and balances in
                        <a href="{{ route('chart-of-accounts') }}">Chart of Accounts</a>.
                    </p>
                @endif

                @if($inventoryNeedsReview)
                    <div class="border-top pt-2 mt-2">
                        <strong>Inventory subledger variance</strong>
                        @if($hasInventoryValue)
                            <div>
                                Posted {{ $formatAmount($inventoryLedgerBalance ?? 0) }} ·
                                Stock at recorded cost {{ $formatAmount($inventoryStockValue) }} ·
                                Difference {{ $formatAmount($inventoryDifference) }}
                            </div>
                        @endif
                        @if($negativeInventory->isNotEmpty())
                            <ul class="mb-1 ps-3">
                                @foreach($negativeInventory as $account)
                                    <li>
                                        <a href="{{ route('general-ledger', $ledgerContext + ['account_id' => $account->id]) }}">{{ $account->name }}</a>
                                        · {{ $formatAmount($account->balance) }}
                                    </li>
                                @endforeach
                            </ul>
                        @endif
                        <div class="mt-1">
                            Confirm the same date and branch, then correct the source receipts, stock adjustments, or returns.
                            Use a journal only after a verified stock count.
                            <a href="{{ route('reports.stock-valuation') }}">Review stock valuation</a>
                            · <a href="{{ route('grn.index') }}">Review goods received</a>
                            @if(!($consolidate ?? false))
                                · <a href="{{ route('general-ledger', $ledgerContext) }}">Review inventory postings</a>
                            @endif
                        </div>
                    </div>
                @endif

                @if($unplaced->isNotEmpty())
                    <div class="border-top pt-2 mt-2">
                        <strong>Accounts need classification</strong>
                        <ul class="mb-1 ps-3">
                            @foreach($unplaced as $account)
                                <li>
                                    {{ $account->code }} · {{ $account->name }} · {{ $formatAmount($account->balance) }}
                                    · <a href="{{ route('general-ledger', $ledgerContext + ['account_id' => $account->id]) }}">Review postings</a>
                                </li>
                            @endforeach
                        </ul>
                        <a href="{{ route('chart-of-accounts') }}">Open Chart of Accounts</a>
                    </div>
                @endif

                @if($unpostedOpenings->isNotEmpty())
                    <div class="border-top pt-2 mt-2">
                        <strong>Opening balances awaiting review</strong>
                        <div>These saved amounts are excluded from report totals until verified and posted.</div>
                        <ul class="mb-1 ps-3">
                            @foreach($unpostedOpenings as $opening)
                                <li>
                                    {{ $opening['code'] }} · {{ $opening['name'] }}
                                    (account #{{ $opening['id'] }}) · {{ $formatAmount($opening['amount']) }}
                                </li>
                            @endforeach
                        </ul>
                        <a href="{{ route('manual-journal') }}">Review opening balances</a>
                    </div>
                @endif

                @if($unmapped->isNotEmpty())
                    <div class="border-top pt-2 mt-2">
                        <strong>Postings missing an account assignment</strong>
                        <div>Correct the account in its original source screen.</div>
                        <a href="{{ route('general-ledger', $ledgerContext + ['account_issue' => 'unmapped']) }}">Review unmapped postings</a>
                        · <a href="{{ route('chart-of-accounts') }}">Open Chart of Accounts</a>
                    </div>
                @endif

                @if($correctionProposals->isNotEmpty())
                    <div class="border-top pt-2 mt-2">
                        <strong>Journal correction proposals</strong>
                        @foreach($correctionProposals as $proposal)
                            @php
                                $proposalDate = $proposal->source_date?->toDateString();
                                $source = array_filter([
                                    'reference' => $proposal->source_reference,
                                    'transaction_type' => $proposal->source_transaction_type,
                                    'source_id' => $proposal->source_related_id,
                                    'source_type' => $proposal->source_related_type,
                                    'posting_branch_id' => $proposal->branch_id,
                                    'entry_id' => !$proposal->source_reference && !$proposal->source_related_id
                                        ? $proposal->source_transaction_id
                                        : null,
                                    'start_date' => $proposalDate,
                                    'end_date' => $proposalDate,
                                ], fn ($value) => $value !== null && $value !== '');
                                $proposalUrl = route('general-ledger', array_merge($ledgerContext, $source));
                            @endphp
                            <div class="border rounded p-2 mt-2 bg-white">
                                <div>
                                    <strong>{{ $proposal->source_reference ?: 'Journal #'.$proposal->source_transaction_id }}</strong>
                                    · {{ $proposalDate }}
                                    · {{ strtoupper($proposal->correction_side) }} {{ $formatAmount($proposal->amount) }}
                                    to {{ $proposal->suspenseAccount?->name ?? 'suspense' }}
                                </div>
                                <div>Source debit {{ $formatAmount($proposal->source_debit) }} · credit {{ $formatAmount($proposal->source_credit) }}</div>
                                <a href="{{ $proposalUrl }}">Review source</a>
                                @if($proposal->status === 'pending')
                                    @if($canManageCorrections)
                                        <form method="POST" action="{{ route('reports.ledger-corrections.approve', $proposal) }}" class="d-inline">
                                            @csrf
                                            <button class="btn btn-sm btn-primary" type="submit"
                                                onclick="return confirm('Post the proposed balancing side to suspense? The source entry will remain unchanged.')">
                                                Approve
                                            </button>
                                        </form>
                                        <form method="POST" action="{{ route('reports.ledger-corrections.reject', $proposal) }}" class="mt-2">
                                            @csrf
                                            <label class="form-label mb-1" for="reject-reason-{{ $proposal->id }}">Reject and review source</label>
                                            <div class="d-flex gap-2">
                                                <input class="form-control form-control-sm" id="reject-reason-{{ $proposal->id }}"
                                                    name="reason" minlength="8" maxlength="1000" required
                                                    placeholder="Reason for rejecting this proposal">
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Reject</button>
                                            </div>
                                        </form>
                                    @else
                                        <span class="text-muted">Awaiting administrator approval.</span>
                                    @endif
                                @elseif($proposal->status === 'rejected')
                                    <div>Rejected: {{ $proposal->rejection_reason }}. Correct the original source entry.</div>
                                @elseif($proposal->status === 'reversed')
                                    <div>The earlier system correction was reversed; the original imbalance remains. Reason: {{ $proposal->reversal_reason }}</div>
                                @elseif($proposal->status === 'approved')
                                    <div>Correction is active. Reverse it before editing the original source.</div>
                                    @if($canManageCorrections)
                                        <form method="POST" action="{{ route('reports.ledger-corrections.reverse', $proposal) }}" class="mt-2">
                                            @csrf
                                            <label class="form-label mb-1" for="reverse-reason-{{ $proposal->id }}">Reason to reverse</label>
                                            <div class="d-flex gap-2">
                                                <input class="form-control form-control-sm" id="reverse-reason-{{ $proposal->id }}"
                                                    name="reason" minlength="8" maxlength="1000" required
                                                    placeholder="Reason for reversing this system correction">
                                                <button class="btn btn-sm btn-outline-danger" type="submit">Reverse correction</button>
                                            </div>
                                        </form>
                                    @endif
                                @endif
                            </div>
                        @endforeach
                    </div>
                @elseif($issues->contains(fn ($entry) => ($entry->transaction_type ?? null) === \App\Models\Transaction::TYPE_JOURNAL))
                    <div class="border-top pt-2 mt-2">
                        <strong>Administrator action required</strong>
                        <div>A safe draft needs a stable source reference and branch. Otherwise, correct the source journal manually.</div>
                    </div>
                @endif

                @if($recentCorrections->isNotEmpty())
                    <div class="border-top pt-2 mt-2">
                        <strong>Recent approved suspense corrections</strong>
                        @foreach($recentCorrections as $correction)
                            <div class="border rounded p-2 mt-2 bg-white">
                                <div>
                                    {{ $correction->source_reference ?: 'Journal #'.$correction->source_transaction_id }}
                                    · {{ $correction->source_date?->toDateString() }}
                                    · {{ strtoupper($correction->correction_side) }} {{ $formatAmount($correction->amount) }}
                                    · {{ $correction->suspenseAccount?->name ?? 'Suspense account' }}
                                    @if($correction->approvedBy)
                                        · approved by {{ $correction->approvedBy->name }}
                                    @endif
                                </div>
                                @if($correction->status === 'approved' && $canManageCorrections)
                                    <form method="POST" action="{{ route('reports.ledger-corrections.reverse', $correction) }}" class="mt-2">
                                        @csrf
                                        <label class="form-label mb-1" for="reverse-reason-{{ $correction->id }}">Reason to reverse</label>
                                        <div class="d-flex gap-2">
                                            <input class="form-control form-control-sm" id="reverse-reason-{{ $correction->id }}"
                                                name="reason" minlength="8" maxlength="1000" required
                                                placeholder="Reason for reversing this system correction">
                                            <button class="btn btn-sm btn-outline-danger" type="submit">Reverse correction</button>
                                        </div>
                                    </form>
                                @endif
                            </div>
                        @endforeach
                    </div>
                @endif
            </div>
        </details>
    @endif
</section>
@endif
