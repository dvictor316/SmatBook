<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ledger_correction_proposals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id')->index();
            $table->string('source_key', 64);
            $table->unsignedBigInteger('source_transaction_id');
            $table->date('source_date');
            $table->string('source_reference', 191)->nullable();
            $table->string('source_transaction_type', 64);
            $table->string('source_related_type', 191)->nullable();
            $table->unsignedBigInteger('source_related_id')->nullable();
            $table->string('branch_id', 64)->nullable();
            $table->string('branch_name', 191)->nullable();
            $table->decimal('source_debit', 15, 2);
            $table->decimal('source_credit', 15, 2);
            $table->decimal('amount', 15, 2);
            $table->string('correction_side', 8);
            $table->string('status', 16)->default('pending')->index();
            $table->unsignedBigInteger('suspense_account_id')->nullable();
            $table->unsignedBigInteger('correction_transaction_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->unsignedBigInteger('rejected_by')->nullable();
            $table->unsignedBigInteger('reversed_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('rejected_at')->nullable();
            $table->timestamp('reversed_at')->nullable();
            $table->text('rejection_reason')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'source_key']);
            $table->index(['company_id', 'branch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ledger_correction_proposals');
    }
};
