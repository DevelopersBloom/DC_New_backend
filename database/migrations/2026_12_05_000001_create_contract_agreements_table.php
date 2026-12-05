<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per re-provide (additional tranche) on a contract — the "Համաձայնագիր".
        Schema::create('contract_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contract_id')->constrained('contracts');
            $table->unsignedBigInteger('deal_id')->nullable()->index();
            $table->string('num');
            $table->unsignedInteger('sequence');
            $table->date('date');
            $table->decimal('amount', 15, 2);
            $table->decimal('lump_rate', 8, 4)->default(0);
            $table->decimal('lump_amount', 15, 2)->default(0);
            $table->decimal('principal_after', 15, 2);
            $table->decimal('interest_annual_rate', 10, 4);
            // Copied from contracts.effective_annual_rate; NOT recalculated for the tranche.
            // See docs/agreements-plan.md, "Known limitation".
            $table->decimal('effective_annual_rate', 10, 4)->nullable();
            $table->date('deadline');
            $table->json('schedule');
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['contract_id', 'sequence']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('contract_agreements');
    }
};
