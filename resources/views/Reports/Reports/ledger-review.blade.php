@php
    $issues = $imbalancedEntries ?? collect();
    $unmapped = $unmappedPostings ?? collect();
    $ledgerGap = abs($ledgerDifference ?? 0);
@endphp

@if($ledgerGap >= 0.01 || $issues->isNotEmpty())
    <div class="alert alert-danger mb-3">
        <div class="fw-semibold">Ledger imbalance detected</div>
        <p class="mb-2">Total debit {{ $formatAmount($ledgerDebits ?? 0) }} · Total credit {{ $formatAmount($ledgerCredits ?? 0) }} · Net difference {{ $formatAmount($ledgerGap) }}</p>
        @if($ledgerGap < 0.01)
            <p class="mb-2">The report totals agree because individual posting differences offset each other. Review the entries below.</p>
        @endif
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
                        ]);
                        if (!isset($source['reference']) && !isset($source['source_id'])) {
                            $source['entry_id'] = $entry->transaction_id;
                        }
                        $sourceUrl = route('general-ledger', array_merge($ledgerContext, $source, ['start_date' => $entryDate, 'end_date' => $entryDate]));
                    @endphp
                    <li>
                        <a href="{{ $sourceUrl }}">{{ $entry->reference ?: 'Posting #'.$entry->transaction_id }}</a>
                        · {{ $entryDate }} · {{ $entry->description ?: $entry->transaction_type }}
                        · Difference {{ $formatAmount(abs((float) $entry->total_debit - (float) $entry->total_credit)) }}
                    </li>
                @endforeach
            </ul>
        @endif
        <details class="small no-print">
            <summary class="fw-semibold">Step-by-step: resolve this imbalance</summary>
            <ol class="mt-2 mb-2 ps-3">
                <li>Open the affected posting and compare its debits, credits, date and branch with the original document.</li>
                <li>Correct the original sale, purchase, payment or opening record. Use Manual Journal for a documented accounting correction.</li>
                <li>Run both reports again for the same date and branch.</li>
            </ol>
            <a href="{{ route('general-ledger', $ledgerContext) }}">Open General Ledger</a>
            · <a href="{{ route('manual-journal') }}">Open Manual Journal</a>
        </details>
    </div>
@endif

@php
    $correctionProposals = $journalCorrectionProposals ?? collect();
    $recentCorrections = $recentLedgerCorrections ?? collect();
    $canManageCorrections = $canManageLedgerCorrections ?? false;
    $eligibleIssueCount = $issues->filter(fn ($entry) => ($entry->transaction_type ?? null) === \App\Models\Transaction::TYPE_JOURNAL)->count();
@endphp

@if($canManageCorrections && $correctionProposals->isNotEmpty())
    <div class="alert alert-info mb-3">
        <div class="fw-semibold">Journal correction proposals</div>
        <p class="mb-2">These drafts do not change report totals. Approval adds only the missing side to a visible suspense account; the original posting remains intact. Review the source carefully before approving.</p>
        @foreach($correctionProposals as $proposal)
            @php
                $proposalDate = $proposal->source_date?->toDateString();
                $source = array_filter([
                    'reference' => $proposal->source_reference,
                    'transaction_type' => $proposal->source_transaction_type,
                    'source_id' => $proposal->source_related_id,
                    'source_type' => $proposal->source_related_type,
                    'branch_id' => $proposal->branch_id,
                    'branch_name' => $proposal->branch_name,
                    'entry_id' => !$proposal->source_reference && !$proposal->source_related_id
                        ? $proposal->source_transaction_id
                        : null,
                    'start_date' => $proposalDate,
                    'end_date' => $proposalDate,
                ], fn ($value) => $value !== null && $value !== '');
                $proposalUrl = route('general-ledger', array_merge($ledgerContext, $source));
            @endphp
            <div class="border rounded p-3 mb-2 bg-white">
                <div>
                    <strong>{{ $proposal->source_reference ?: 'Journal #'.$proposal->source_transaction_id }}</strong>
                    · {{ $proposalDate }}
                    · Proposed {{ strtoupper($proposal->correction_side) }} {{ $formatAmount($proposal->amount) }}
                    @if($proposal->suspenseAccount)
                        to {{ $proposal->suspenseAccount->name }}
                    @else
                        to the system suspense account for this posting side
                    @endif
                </div>
                <div class="small text-muted mb-2">
                    Source totals: debit {{ $formatAmount($proposal->source_debit) }},
                    credit {{ $formatAmount($proposal->source_credit) }}.
                </div>
                <a class="btn btn-sm btn-outline-secondary" href="{{ $proposalUrl }}">Review source in General Ledger</a>
                @if($proposal->status === 'pending')
                    <form method="POST" action="{{ route('reports.ledger-corrections.approve', $proposal) }}" class="d-inline">
                        @csrf
                        <button class="btn btn-sm btn-primary" type="submit"
                            onclick="return confirm('Post the proposed balancing side to the suspense account? The original journal will not be edited.')">
                            Approve and post
                        </button>
                    </form>
                    <form method="POST" action="{{ route('reports.ledger-corrections.reject', $proposal) }}" class="mt-2">
                        @csrf
                        <label class="form-label small mb-1" for="reject-reason-{{ $proposal->id }}">Reject and review source</label>
                        <div class="d-flex gap-2">
                            <input class="form-control form-control-sm" id="reject-reason-{{ $proposal->id }}"
                                name="reason" minlength="8" maxlength="1000" required
                                placeholder="Why is this draft not appropriate?">
                            <button class="btn btn-sm btn-outline-danger" type="submit">Reject</button>
                        </div>
                    </form>
                @elseif($proposal->status === 'rejected')
                    <div class="small text-warning mt-2">
                        Rejected; the original imbalance remains. Reason: {{ $proposal->rejection_reason }}
                    </div>
                @elseif($proposal->status === 'reversed')
                    <div class="small text-warning mt-2">
                        The earlier system correction was reversed; the original imbalance remains. Reason: {{ $proposal->reversal_reason }}
                    </div>
                @elseif($proposal->status === 'approved')
                    <div class="small text-warning mt-2">
                        An approved system correction is already active. Reverse it before changing the source posting.
                    </div>
                @endif
            </div>
        @endforeach
    </div>
@elseif($canManageCorrections && $eligibleIssueCount > 0)
    <div class="alert alert-warning mb-3">
        <strong>A journal imbalance needs manual review.</strong>
        <p class="mb-0">A safe draft could not be generated because the source lacks a stable reference or branch identity. Open the source in General Ledger and correct it there; no automatic posting was made.</p>
    </div>
@endif

@if($canManageCorrections && $recentCorrections->isNotEmpty())
    <div class="alert alert-success mb-3">
        <div class="fw-semibold">Recent approved suspense corrections</div>
        <p class="mb-2">These entries are visible in the ledger. Reverse a system correction before editing its original source, or the two changes may create a new imbalance.</p>
        @foreach($recentCorrections as $correction)
            <div class="border rounded p-3 mb-2 bg-white">
                <div>
                    <strong>{{ $correction->source_reference ?: 'Journal #'.$correction->source_transaction_id }}</strong>
                    · {{ $correction->source_date?->toDateString() }}
                    · {{ strtoupper($correction->correction_side) }} {{ $formatAmount($correction->amount) }}
                    · {{ $correction->suspenseAccount?->name ?? 'Suspense account' }}
                    @if($correction->approvedBy)
                        · approved by {{ $correction->approvedBy->name }}
                    @endif
                </div>
                @if($correction->status === 'approved')
                    <form method="POST" action="{{ route('reports.ledger-corrections.reverse', $correction) }}" class="mt-2">
                        @csrf
                        <label class="form-label small mb-1" for="reverse-reason-{{ $correction->id }}">Reason to reverse</label>
                        <div class="d-flex gap-2">
                            <input class="form-control form-control-sm" id="reverse-reason-{{ $correction->id }}"
                                name="reason" minlength="8" maxlength="1000" required
                                placeholder="Why should this system correction be reversed?">
                            <button class="btn btn-sm btn-outline-danger" type="submit">Reverse correction</button>
                        </div>
                    </form>
                @endif
            </div>
        @endforeach
    </div>
@endif

@if($unmapped->isNotEmpty())
    <div class="alert alert-warning mb-3">
        <strong>Postings are missing an account assignment</strong>
        <p class="mb-2">These postings are excluded from the account balances. Review each posting against its source document and correct its account assignment in the original screen.</p>
        <a href="{{ route('general-ledger', $ledgerContext + ['account_issue' => 'unmapped']) }}">Review unmapped postings in General Ledger</a>
        · <a href="{{ route('chart-of-accounts') }}">Open Chart of Accounts</a>
    </div>
@endif
