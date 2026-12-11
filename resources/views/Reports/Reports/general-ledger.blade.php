<?php $page = 'general-ledger'; ?>
@extends('layout.mainlayout')

@section('content')
@php
    $source = $source ?? [];
    $ledgerContext = [
        'branch_id' => $activeBranch['id'] ?? null,
        'branch_scope' => $activeBranch['scope'] ?? 'branch',
        'end_date' => $endDate ?? null,
        'from_inception' => 1,
    ];
@endphp
<style>
    .ledger-summary-value {
        font-size: clamp(0.9rem, 1.6vw, 1.02rem);
        line-height: 1.2;
        font-variant-numeric: tabular-nums;
        overflow-wrap: anywhere;
        word-break: break-word;
    }
</style>
<div class="page-wrapper">
    <div class="content container-fluid">
        <div class="page-header mb-3">
            <div class="row align-items-center">
                <div class="col">
                    <h4 class="mb-1">General Ledger</h4>
                    <p class="text-muted mb-0 small">Detailed debit/credit journal by account and period.</p>
                </div>
                <div class="col-auto d-flex gap-2">
                    <a href="{{ route('trial-balance') }}" class="btn btn-outline-secondary btn-sm">Trial Balance</a>
                    <a href="{{ route('balance-sheet') }}" class="btn btn-outline-secondary btn-sm">Balance Sheet</a>
                </div>
            </div>
        </div>
        @include('Reports.partials.context-strip', [
            'reportLabel' => 'General Ledger Report',
            'periodLabel' => 'Period: ' . ($startDate ?? '') . ' to ' . ($endDate ?? ''),
        ])

        @if(!empty($message))
            <div class="alert alert-warning">{{ $message }}</div>
        @endif

        <div class="card border-0 shadow-sm mb-3">
            <div class="card-body">
                @if($unmappedOnly ?? false)
                    <div class="alert alert-warning py-2">Showing postings without an account in this workspace. Verify the original document and correct the account assignment there.</div>
                @elseif($source !== [])
                    <div class="alert alert-info py-2">Showing posted entries for {{ $source['reference'] ?? (isset($source['source_type'], $source['source_id']) ? class_basename($source['source_type']).' #'.$source['source_id'] : ('posting #'.($source['entry_id'] ?? '—'))) }}.</div>
                @endif
                <form method="GET" class="row g-2 align-items-end">
                    @foreach($source as $field => $value)
                        <input type="hidden" name="{{ $field }}" value="{{ $value }}">
                    @endforeach
                    @if($unmappedOnly ?? false)
                        <input type="hidden" name="account_issue" value="unmapped">
                    @endif
                    <div class="col-md-3">
                        <label class="form-label small">Start Date</label>
                        <input type="date" name="start_date" class="form-control" value="{{ $startDate ?? '' }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">End Date</label>
                        <input type="date" name="end_date" class="form-control" value="{{ $endDate ?? '' }}">
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Account</label>
                        <select name="account_id" class="form-select">
                            <option value="">All Accounts</option>
                            @foreach(($accounts ?? collect()) as $account)
                                <option value="{{ $account->id }}" @selected((string)($selectedAccountId ?? '') === (string)$account->id)>
                                    {{ $account->code }} - {{ $account->name }}
                                </option>
                            @endforeach
                        </select>
                    </div>
                    <div class="col-md-3">
                        <label class="form-label small">Search</label>
                        <input type="text" name="search" class="form-control" placeholder="Reference/Description" value="{{ $search ?? '' }}">
                    </div>
                    <div class="col-12 d-flex gap-2 mt-2">
                        <button class="btn btn-primary btn-sm text-white">Apply Filter</button>
                        <a href="{{ route('general-ledger') }}" class="btn btn-light btn-sm border">Reset</a>
                    </div>
                </form>
            </div>
        </div>

        <div class="row mb-3">
            <div class="col-md-3">
                <div class="card border-0 shadow-sm"><div class="card-body py-3"><div class="small text-muted">Total Debit</div><div class="h5 mb-0 ledger-summary-value">₦{{ \App\Support\CompactNumber::format((float)($totals['debit'] ?? 0), 2) }}</div></div></div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm"><div class="card-body py-3"><div class="small text-muted">Total Credit</div><div class="h5 mb-0 ledger-summary-value">₦{{ \App\Support\CompactNumber::format((float)($totals['credit'] ?? 0), 2) }}</div></div></div>
            </div>
            <div class="col-md-3">
                <div class="card border-0 shadow-sm"><div class="card-body py-3"><div class="small text-muted">{{ $selectedAccountId ? 'Net debit less credit' : 'Debit less credit' }}</div><div class="h5 mb-0 ledger-summary-value">₦{{ \App\Support\CompactNumber::format((float)($totals['debit'] ?? 0) - (float)($totals['credit'] ?? 0), 2) }}</div></div></div>
            </div>
        </div>

        <div class="card border-0 shadow-sm">
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead>
                        <tr>
                            <th>Date</th>
                            <th>Reference</th>
                            <th>Account</th>
                            <th>Description</th>
                            <th class="text-end">Debit</th>
                            <th class="text-end">Credit</th>
                            <th>Type</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse(($entries ?? collect()) as $entry)
                            <tr>
                                <td>{{ optional($entry->transaction_date)->format('Y-m-d') }}</td>
                                <td>
                                    {{ $entry->reference ?? '—' }}
                                    @if($source === [] && ($entry->reference || ($entry->related_id && $entry->related_type)))
                                        @php $linkSource = $entry->related_id && $entry->related_type
                                            ? ['source_id' => $entry->related_id, 'source_type' => $entry->related_type]
                                            : ['reference' => $entry->reference]; @endphp
                                        <a class="d-block small" href="{{ route('general-ledger', $ledgerContext + $linkSource) }}">View source postings</a>
                                    @endif
                                </td>
                                <td>
                                    @if($entry->account)
                                        {{ $entry->account->code }} {{ $entry->account->name }}
                                    @else
                                        <span class="text-danger">Account assignment missing</span>
                                        @if($entry->account_id)<small>#{{ $entry->account_id }}</small>@endif
                                    @endif
                                </td>
                                <td>{{ $entry->description ?? '-' }}</td>
                                <td class="text-end">{{ \App\Support\CompactNumber::format((float)$entry->debit, 2) }}</td>
                                <td class="text-end">{{ \App\Support\CompactNumber::format((float)$entry->credit, 2) }}</td>
                                <td>
                                    {{ $entry->transaction_type ?? '-' }}
                                    @if(isset($reversibleEntries[$entry->id]))
                                        <details class="mt-2">
                                            <summary class="text-primary text-nowrap">Reverse posting</summary>
                                            <form method="POST" action="{{ route('general-ledger.reverse', ['entryId' => $entry->id] + array_filter($ledgerContext)) }}" class="mt-2">
                                                @csrf
                                                <p class="small mb-2">This posts a permanent reversal of the complete journal and records your name and reason. Check the source before continuing.</p>
                                                <label class="d-block small mb-2">
                                                    Reason
                                                    <input name="reason" class="form-control form-control-sm" maxlength="150" required>
                                                </label>
                                                <label class="d-block small mb-2">
                                                    Your login password
                                                    <input name="password" type="password" class="form-control form-control-sm" autocomplete="current-password" required>
                                                </label>
                                                <button class="btn btn-outline-danger btn-sm text-nowrap" type="submit">Confirm reversal</button>
                                            </form>
                                        </details>
                                    @endif
                                    @if(isset($deletableEntries[$entry->id]))
                                        <details class="mt-2">
                                            <summary class="text-danger text-nowrap">Delete posting</summary>
                                            <div class="mt-2">
                                                <p class="small mb-2">This removes every line in this balanced posting from active ledger reports. The original lines and deletion reason are retained in the activity log.</p>
                                                <button type="button" class="btn btn-outline-danger btn-sm text-nowrap"
                                                    onclick="if (window.confirm('Are you sure you are ready to delete this complete ledger posting?')) { const stage = document.getElementById('ledger-delete-auth-{{ $entry->id }}'); stage.hidden = false; this.hidden = true; stage.querySelector('input[name=reason]').focus(); }">
                                                    Continue to password
                                                </button>
                                                <form id="ledger-delete-auth-{{ $entry->id }}" method="POST" hidden action="{{ route('general-ledger.delete', ['entryId' => $entry->id] + array_filter($ledgerContext)) }}" class="mt-2">
                                                    @csrf
                                                    <label class="d-block small mb-2">
                                                        Reason for deletion
                                                        <input name="reason" class="form-control form-control-sm" maxlength="150" required>
                                                    </label>
                                                    <label class="d-block small mb-2">
                                                        Your login password
                                                        <input name="password" type="password" class="form-control form-control-sm" autocomplete="current-password" required>
                                                    </label>
                                                    <button class="btn btn-danger btn-sm text-nowrap" type="submit">Confirm delete</button>
                                                </form>
                                            </div>
                                        </details>
                                    @elseif($entry->transaction_type === \App\Models\Transaction::TYPE_ADJUSTMENT && str_starts_with((string) $entry->reference, 'STK-ADJ-'))
                                        <span class="d-inline-block mt-2 small text-muted">Correct from Inventory to keep stock and ledger aligned.</span>
                                    @endif
                                </td>
                            </tr>
                        @empty
                            <tr><td colspan="7" class="text-center text-muted py-4">No ledger entries found.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
            @if(is_object($entries ?? null) && method_exists($entries, 'links'))
                <div class="card-footer bg-white">{{ $entries->links() }}</div>
            @endif
        </div>
    </div>
</div>
@endsection
