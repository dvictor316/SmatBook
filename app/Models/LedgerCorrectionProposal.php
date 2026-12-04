<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class LedgerCorrectionProposal extends Model
{
    protected $fillable = [
        'company_id',
        'source_key',
        'source_transaction_id',
        'source_date',
        'source_reference',
        'source_transaction_type',
        'source_related_type',
        'source_related_id',
        'branch_id',
        'branch_name',
        'source_debit',
        'source_credit',
        'amount',
        'correction_side',
        'status',
        'suspense_account_id',
        'correction_transaction_id',
        'created_by',
        'approved_by',
        'rejected_by',
        'reversed_by',
        'approved_at',
        'rejected_at',
        'reversed_at',
        'rejection_reason',
        'reversal_reason',
    ];

    protected $casts = [
        'source_date' => 'date',
        'source_debit' => 'decimal:2',
        'source_credit' => 'decimal:2',
        'amount' => 'decimal:2',
        'approved_at' => 'datetime',
        'rejected_at' => 'datetime',
        'reversed_at' => 'datetime',
    ];

    public function suspenseAccount()
    {
        return $this->belongsTo(Account::class, 'suspense_account_id')->withTrashed();
    }

    public function correctionTransaction()
    {
        return $this->belongsTo(Transaction::class, 'correction_transaction_id')->withTrashed();
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function approvedBy()
    {
        return $this->belongsTo(User::class, 'approved_by');
    }
}
