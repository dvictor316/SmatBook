<?php $page = 'manual-journal'; ?>
@extends('layout.mainlayout')
@section('content')

<style>
    .journal-shell {
        display: grid;
        gap: 20px;
    }

    .journal-card {
        border: 1px solid #dbe7ff;
        border-radius: 18px;
        background: linear-gradient(180deg, #ffffff 0%, #f8fbff 100%);
        box-shadow: 0 12px 28px rgba(15, 23, 42, 0.05);
    }

    .journal-card .card-body {
        padding: 22px;
    }

    .journal-line-grid {
        display: grid;
        grid-template-columns: minmax(240px, 2fr) minmax(120px, 0.8fr) minmax(120px, 0.8fr) minmax(200px, 1.4fr) auto;
        gap: 10px;
        align-items: center;
        margin-bottom: 10px;
    }

    .journal-line-head {
        font-size: 0.72rem;
        font-weight: 800;
        color: #64748b;
        text-transform: uppercase;
        letter-spacing: 0.08em;
        margin-bottom: 8px;
    }

    .journal-line {
        padding: 12px;
        border: 1px solid #e6eefc;
        border-radius: 14px;
        background: #fff;
    }

    .journal-line-helper {
        margin-top: 8px;
        font-size: 0.78rem;
        color: #64748b;
    }

    .journal-side-locked {
        background: #f8fafc !important;
        color: #94a3b8 !important;
        cursor: not-allowed;
    }

    .journal-debit::-webkit-outer-spin-button,
    .journal-debit::-webkit-inner-spin-button,
    .journal-credit::-webkit-outer-spin-button,
    .journal-credit::-webkit-inner-spin-button {
        -webkit-appearance: none;
        margin: 0;
    }

    .journal-debit,
    .journal-credit {
        -moz-appearance: textfield;
    }

    .journal-totals {
        display: flex;
        justify-content: flex-end;
        gap: 14px;
        flex-wrap: wrap;
        margin-top: 16px;
    }

    .journal-total-chip {
        min-width: 160px;
        padding: 12px 14px;
        border-radius: 14px;
        background: #f8fbff;
        border: 1px solid #dbe7ff;
    }

    .journal-total-chip small {
        display: block;
        font-size: 0.7rem;
        font-weight: 700;
        text-transform: uppercase;
        color: #64748b;
        margin-bottom: 4px;
    }

    .journal-total-chip strong {
        font-size: 1rem;
        color: #0f172a;
    }

    .journal-diff-chip strong {
        color: #0f3a8a;
    }

    .journal-status-ok {
        color: #166534;
    }

    .journal-status-bad {
        color: #b91c1c;
    }

    @media (max-width: 991px) {
        .journal-line-head {
            display: none;
        }

        .journal-line-grid {
            grid-template-columns: 1fr;
        }
    }
</style>

<div class="page-wrapper">
    <div class="content container-fluid">
        <div class="row">
            <div class="col-xl-3 col-md-4">
                <div class="card">
                    <div class="card-body">
                        <div class="page-header">
                            <div class="content-page-header">
                                <h5>Settings</h5>
                            </div>
                        </div>
                        @component('components.settings-menu')
                        @endcomponent
                    </div>
                </div>
            </div>

            <div class="col-xl-9 col-md-8">
                <div class="content-page-header d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                    <div>
                        <h4 class="mb-1">Manual Journal Entry</h4>
                        <p class="text-muted mb-0">Post balanced debit and credit entries directly into the general ledger.</p>
                    </div>
                    <span class="badge bg-primary-subtle text-primary border border-primary-subtle px-3 py-2">Core Accounting Control</span>
                </div>

                <div class="journal-shell">
                    <div class="card journal-card">
                        <div class="card-body">
                            <div class="alert alert-info" role="note">
                                <strong>Inventory safeguard:</strong> Record stock received through Purchases and stock counts through Inventory. Do not reuse stock or reversal references in a manual journal. Journals that change Inventory/Stock accounts require a clear reason and confirmation that the stock count and source records were checked.
                            </div>
                            <form method="POST" action="{{ route('settings.manual-journal.store') }}" id="manualJournalForm">
                                @csrf
                                <div class="row g-3 mb-3">
                                    <div class="col-md-3">
                                        <label class="form-label">Date</label>
                                        <input type="date" name="transaction_date" class="form-control" value="{{ old('transaction_date', now()->toDateString()) }}" required>
                                    </div>
                                    <div class="col-md-3">
                                        <label class="form-label">Reference</label>
                                        <input type="text" name="reference" class="form-control" value="{{ old('reference') }}" placeholder="JRNL-20260315-01">
                                    </div>
                                    <div class="col-md-6">
                                        <label class="form-label">Description</label>
                                        <input type="text" name="description" class="form-control" value="{{ old('description') }}" placeholder="Month-end reclassification">
                                    </div>
                                </div>

                                <div class="journal-line-head journal-line-grid">
                                    <div>Account</div>
                                    <div>Debit</div>
                                    <div>Credit</div>
                                    <div>Memo</div>
                                    <div></div>
                                </div>

                                <div id="journalLines">
                                    @php
                                        $oldLines = old('lines', [
                                            ['account_id' => '', 'debit' => '', 'credit' => '', 'memo' => ''],
                                            ['account_id' => '', 'debit' => '', 'credit' => '', 'memo' => ''],
                                        ]);
                                    @endphp

                                    @foreach($oldLines as $index => $line)
                                        <div class="journal-line journal-line-grid">
                                            <div>
                                                <select name="lines[{{ $index }}][account_id]" class="form-select">
                                                    <option value="">Select account</option>
                                                    @foreach($accounts as $account)
                                                        <option value="{{ $account->id }}" {{ (string) ($line['account_id'] ?? '') === (string) $account->id ? 'selected' : '' }}>
                                                            {{ $account->code }} - {{ $account->name }}
                                                        </option>
                                                    @endforeach
                                                </select>
                                            </div>
                                            <div>
                                                <input type="number" step="0.01" min="0" inputmode="decimal" autocomplete="off" name="lines[{{ $index }}][debit]" class="form-control journal-debit" value="{{ $line['debit'] ?? '' }}" placeholder="0.00">
                                            </div>
                                            <div>
                                                <input type="number" step="0.01" min="0" inputmode="decimal" autocomplete="off" name="lines[{{ $index }}][credit]" class="form-control journal-credit" value="{{ $line['credit'] ?? '' }}" placeholder="0.00">
                                            </div>
                                            <div>
                                                <input type="text" name="lines[{{ $index }}][memo]" class="form-control" value="{{ $line['memo'] ?? '' }}" placeholder="Optional line note">
                                            </div>
                                            <div class="text-end">
                                                <button type="button" class="btn btn-light border journal-remove-line">Remove</button>
                                            </div>
                                        </div>
                                    @endforeach
                                </div>

                                <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mt-3">
                                    <div class="d-flex flex-wrap gap-2">
                                        <button type="button" class="btn btn-outline-primary" id="addJournalLine">Add Line</button>
                                        <button type="button" class="btn btn-outline-secondary" id="autoBalanceJournal">Auto Balance</button>
                                    </div>
                                    <div class="journal-totals">
                                        <div class="journal-total-chip">
                                            <small>Total Debit</small>
                                            <strong id="journalDebitTotal">0.00</strong>
                                        </div>
                                        <div class="journal-total-chip">
                                            <small>Total Credit</small>
                                            <strong id="journalCreditTotal">0.00</strong>
                                        </div>
                                        <div class="journal-total-chip journal-diff-chip">
                                            <small>Difference</small>
                                            <strong id="journalDifferenceTotal">0.00</strong>
                                        </div>
                                        <div class="journal-total-chip">
                                            <small>Status</small>
                                            <strong id="journalBalanceStatus" class="journal-status-bad">Not Balanced</strong>
                                        </div>
                                    </div>
                                </div>

                                <div class="journal-line-helper">
                                    Enter only one side per row. Use one row for the debit account and another row for the credit account.
                                </div>

                                <div class="form-check mt-3">
                                    <input class="form-check-input" type="checkbox" name="inventory_posting_confirmed" value="1" id="inventoryPostingConfirmed" {{ old('inventory_posting_confirmed') ? 'checked' : '' }}>
                                    <label class="form-check-label" for="inventoryPostingConfirmed">
                                        I checked the stock count and source records and confirmed this journal does not duplicate a purchase, sale, or inventory adjustment.
                                    </label>
                                    @error('inventory_posting_confirmed')
                                        <div class="text-danger small mt-1">{{ $message }}</div>
                                    @enderror
                                </div>

                                <div class="text-end mt-4">
                                    <button type="submit" class="btn btn-primary px-4">Post Journal Entry</button>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="card journal-card">
                        <div class="card-body">
                            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-3">
                                <div>
                                    <h5 class="mb-1">Recent Journal Entries</h5>
                                    <p class="text-muted mb-0">Latest manual journals grouped by entry.</p>
                                </div>
                            </div>

                            @forelse($recentJournalGroups as $reference => $entries)
                                @php
                                    $journalPosting = $entries->first(fn ($entry) =>
                                        $entry->related_type === \App\Models\Transaction::class
                                        && (int) $entry->related_id === (int) $entry->id
                                    ) ?? $entries->first();
                                    $canDeleteJournal = auth()->user()?->canManageRoles()
                                        && $journalPosting?->related_type === \App\Models\Transaction::class
                                        && (int) $journalPosting?->related_id === (int) $journalPosting?->id;
                                @endphp
                                <div class="border rounded-4 p-3 mb-3">
                                    <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                                        <div>
                                            <strong>{{ $journalPosting->reference ?: 'JRNL-' . $journalPosting->id }}</strong>
                                            <div class="text-muted small">{{ optional($journalPosting->transaction_date)->format('d M Y') }}</div>
                                        </div>
                                        <div class="d-flex align-items-center gap-2">
                                            <span class="badge bg-light text-dark">{{ $entries->count() }} line(s)</span>
                                            @if($canDeleteJournal)
                                                <details>
                                                    <summary class="btn btn-outline-danger btn-sm">Delete journal</summary>
                                                    <div class="border rounded p-3 mt-2 bg-white" style="min-width:min(320px, 80vw)">
                                                        <p class="small mb-2">This removes all lines in this journal from active reports. The deletion reason and original lines are retained in the audit log.</p>
                                                        <button type="button" class="btn btn-danger btn-sm"
                                                            onclick="if (window.confirm('Are you sure you are ready to delete this complete journal entry?')) { const form = this.nextElementSibling; form.hidden = false; this.hidden = true; form.querySelector('input[name=reason]').focus(); }">
                                                            Continue to password
                                                        </button>
                                                        <form method="POST" hidden action="{{ route('settings.manual-journal.delete', $journalPosting->id) }}" class="mt-2">
                                                            @csrf
                                                            <label class="form-label small mb-1">Reason for deletion</label>
                                                            <input name="reason" class="form-control form-control-sm mb-2" maxlength="150" required>
                                                            <label class="form-label small mb-1">Your login password</label>
                                                            <input name="password" type="password" class="form-control form-control-sm mb-2" autocomplete="current-password" required>
                                                            <button class="btn btn-danger btn-sm" type="submit">Confirm delete</button>
                                                        </form>
                                                    </div>
                                                </details>
                                            @endif
                                        </div>
                                    </div>
                                    <div class="table-responsive">
                                        <table class="table table-sm align-middle mb-0">
                                            <thead>
                                                <tr>
                                                    <th>Account</th>
                                                    <th>Description</th>
                                                    <th class="text-end">Debit</th>
                                                    <th class="text-end">Credit</th>
                                                </tr>
                                            </thead>
                                            <tbody>
                                                @foreach($entries as $entry)
                                                    <tr>
                                                        <td>{{ optional($entry->account)->code }} - {{ optional($entry->account)->name ?: 'Account' }}</td>
                                                        <td>{{ $entry->description ?: '-' }}</td>
                                                        <td class="text-end">{{ \App\Support\CompactNumber::format((float) $entry->debit, 2) }}</td>
                                                        <td class="text-end">{{ \App\Support\CompactNumber::format((float) $entry->credit, 2) }}</td>
                                                    </tr>
                                                @endforeach
                                            </tbody>
                                        </table>
                                    </div>
                                </div>
                            @empty
                                <div class="text-center text-muted py-4">
                                    No manual journal entries yet.
                                </div>
                            @endforelse
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
document.addEventListener('DOMContentLoaded', function () {
    const journalLines = document.getElementById('journalLines');
    const addLineBtn = document.getElementById('addJournalLine');
    const autoBalanceBtn = document.getElementById('autoBalanceJournal');
    const manualJournalForm = document.getElementById('manualJournalForm');
    const debitTotal = document.getElementById('journalDebitTotal');
    const creditTotal = document.getElementById('journalCreditTotal');
    const differenceTotal = document.getElementById('journalDifferenceTotal');
    const balanceStatus = document.getElementById('journalBalanceStatus');

    const accountOptions = @json(
        $accounts->map(fn ($account) => [
            'id' => $account->id,
            'label' => $account->code . ' - ' . $account->name,
        ])->values()
    );

    function buildAccountOptions() {
        const options = ['<option value="">Select account</option>'];
        accountOptions.forEach((account) => {
            options.push(`<option value="${account.id}">${account.label}</option>`);
        });

        return options.join('');
    }

    function amountToCents(value) {
        const normalized = String(value ?? '').replace(/,/g, '').trim();
        if (normalized === '') {
            return 0;
        }

        const parsed = Number(normalized);
        if (!Number.isFinite(parsed) || parsed <= 0) {
            return 0;
        }

        return Math.round(parsed * 100);
    }

    function centsToAmount(cents) {
        return (Math.max(0, cents) / 100).toFixed(2);
    }

    function normalizeAmountInput(input) {
        if (!input) return 0;

        const cents = amountToCents(input.value);
        input.value = cents > 0 ? centsToAmount(cents) : '';

        return cents;
    }

    function getRowAmountCents(row, selector) {
        const input = row?.querySelector(selector);
        return amountToCents(input?.value);
    }

    function getTotalsInCents() {
        const debit = Array.from(document.querySelectorAll('.journal-debit')).reduce((sum, input) => sum + amountToCents(input.value), 0);
        const credit = Array.from(document.querySelectorAll('.journal-credit')).reduce((sum, input) => sum + amountToCents(input.value), 0);

        return {
            debit,
            credit,
            difference: debit - credit,
        };
    }

    function findLastPopulatedInput(selector) {
        return Array.from(document.querySelectorAll(selector))
            .reverse()
            .find((input) => !input.disabled && amountToCents(input.value) > 0);
    }

    function softlyFixMinorDifference(maxDifferenceCents = 5) {
        const totals = getTotalsInCents();
        const difference = totals.difference;
        const absoluteDifference = Math.abs(difference);

        if (absoluteDifference === 0 || absoluteDifference > maxDifferenceCents) {
            return false;
        }

        const targetSelector = difference > 0 ? '.journal-credit' : '.journal-debit';
        const targetInput = findLastPopulatedInput(targetSelector);
        if (!targetInput) {
            return false;
        }

        const currentCents = amountToCents(targetInput.value);
        const correctedCents = currentCents + absoluteDifference;
        targetInput.value = centsToAmount(correctedCents);

        const row = targetInput.closest('.journal-line');
        if (row) {
            syncRowInputs(row);
        }

        return true;
    }

    function recalcTotals() {
        const totals = getTotalsInCents();
        const debit = totals.debit;
        const credit = totals.credit;
        const difference = totals.difference;

        debitTotal.textContent = centsToAmount(debit);
        creditTotal.textContent = centsToAmount(credit);
        differenceTotal.textContent = centsToAmount(Math.abs(difference));

        if (difference === 0 && debit > 0 && credit > 0) {
            balanceStatus.textContent = 'Balanced';
            balanceStatus.classList.remove('journal-status-bad');
            balanceStatus.classList.add('journal-status-ok');
        } else {
            balanceStatus.textContent = 'Not Balanced';
            balanceStatus.classList.remove('journal-status-ok');
            balanceStatus.classList.add('journal-status-bad');
        }
    }

    function bindLineEvents(container) {
        container.querySelectorAll('.journal-debit, .journal-credit').forEach((input) => {
            input.addEventListener('wheel', function (event) {
                event.preventDefault();
                this.blur();
            }, { passive: false });

            input.addEventListener('keydown', function (event) {
                if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
                    event.preventDefault();
                }
            });

            input.addEventListener('input', function () {
                const row = this.closest('.journal-line');
                if (!row) return;

                syncRowInputs(row);

                recalcTotals();
            });

            input.addEventListener('blur', function () {
                normalizeAmountInput(this);

                const row = this.closest('.journal-line');
                if (row) {
                    syncRowInputs(row);
                }
                recalcTotals();
            });
        });

        container.querySelectorAll('.journal-remove-line').forEach((button) => {
            button.addEventListener('click', function () {
                const rows = journalLines.querySelectorAll('.journal-line');
                if (rows.length <= 2) return;
                this.closest('.journal-line')?.remove();
                reindexLines();
                recalcTotals();
            });
        });
    }

    function reindexLines() {
        Array.from(journalLines.querySelectorAll('.journal-line')).forEach((line, index) => {
            line.querySelectorAll('input, select').forEach((field) => {
                field.name = field.name.replace(/lines\[\d+\]/, `lines[${index}]`);
            });
        });
    }

    function createLine(index) {
        const wrapper = document.createElement('div');
        wrapper.className = 'journal-line journal-line-grid';
        wrapper.innerHTML = `
            <div>
                <select name="lines[${index}][account_id]" class="form-select">
                    ${buildAccountOptions()}
                </select>
            </div>
            <div>
                <input type="number" step="0.01" min="0" inputmode="decimal" autocomplete="off" name="lines[${index}][debit]" class="form-control journal-debit" placeholder="0.00">
            </div>
            <div>
                <input type="number" step="0.01" min="0" inputmode="decimal" autocomplete="off" name="lines[${index}][credit]" class="form-control journal-credit" placeholder="0.00">
            </div>
            <div>
                <input type="text" name="lines[${index}][memo]" class="form-control" placeholder="Optional line note">
            </div>
            <div class="text-end">
                <button type="button" class="btn btn-light border journal-remove-line">Remove</button>
            </div>
        `;
        return wrapper;
    }

    function syncRowInputs(row) {
        const debitInput = row.querySelector('.journal-debit');
        const creditInput = row.querySelector('.journal-credit');
        if (!debitInput || !creditInput) return;

        const debitValue = getRowAmountCents(row, '.journal-debit');
        const creditValue = getRowAmountCents(row, '.journal-credit');

        if (debitValue > 0) {
            creditInput.value = '';
            creditInput.disabled = true;
            creditInput.classList.add('journal-side-locked');
            creditInput.placeholder = 'Use another row';
        } else {
            creditInput.disabled = false;
            creditInput.classList.remove('journal-side-locked');
            creditInput.placeholder = '0.00';
        }

        if (creditValue > 0) {
            debitInput.value = '';
            debitInput.disabled = true;
            debitInput.classList.add('journal-side-locked');
            debitInput.placeholder = 'Use another row';
        } else {
            debitInput.disabled = false;
            debitInput.classList.remove('journal-side-locked');
            debitInput.placeholder = '0.00';
        }
    }

    addLineBtn?.addEventListener('click', function () {
        const index = journalLines.querySelectorAll('.journal-line').length;
        const wrapper = createLine(index);
        journalLines.appendChild(wrapper);
        bindLineEvents(wrapper);
        syncRowInputs(wrapper);
        recalcTotals();
    });

    autoBalanceBtn?.addEventListener('click', function () {
        const totals = getTotalsInCents();
        const difference = totals.difference;

        if (difference === 0) {
            recalcTotals();
            return;
        }

        const targetClass = difference > 0 ? '.journal-credit' : '.journal-debit';
        const amount = centsToAmount(Math.abs(difference));
        let targetInput = Array.from(document.querySelectorAll(targetClass)).find((input) => {
            const row = input.closest('.journal-line');
            const debitValue = getRowAmountCents(row, '.journal-debit');
            const creditValue = getRowAmountCents(row, '.journal-credit');
            return input && !input.disabled
                && debitValue === 0
                && creditValue === 0;
        });

        if (!targetInput) {
            const index = journalLines.querySelectorAll('.journal-line').length;
            const wrapper = createLine(index);
            journalLines.appendChild(wrapper);
            bindLineEvents(wrapper);
            targetInput = wrapper.querySelector(targetClass);
        }

        if (targetInput) {
            targetInput.value = amount;
            const row = targetInput.closest('.journal-line');
            if (row) {
                syncRowInputs(row);
            }
        }

        recalcTotals();
    });

    manualJournalForm?.addEventListener('submit', function () {
        document.querySelectorAll('.journal-debit, .journal-credit').forEach((input) => {
            normalizeAmountInput(input);

            const row = input.closest('.journal-line');
            if (row) {
                syncRowInputs(row);
            }
        });

        softlyFixMinorDifference();
        recalcTotals();
    });

    bindLineEvents(document);
    document.querySelectorAll('.journal-line').forEach(syncRowInputs);
    recalcTotals();
});
</script>
@endsection
