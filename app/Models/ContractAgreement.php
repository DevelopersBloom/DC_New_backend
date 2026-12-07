<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Schema;

/**
 * Agreement (Համաձայնագիր) documenting one re-provide tranche on a contract.
 *
 * The schedule is a snapshot taken right after the re-provide rebuilt the payments, so the
 * document stays reproducible after later payments / schedule rebuilds.
 */
class ContractAgreement extends Model
{
    use SoftDeletes;

    private static ?bool $tableExists = null;

    /**
     * Whether the contract_agreements table exists. The feature switches itself off when the
     * migration has not been run, so contracts and re-provides keep working without it.
     */
    public static function available(): bool
    {
        return self::$tableExists ??= Schema::hasTable((new static)->getTable());
    }

    protected $fillable = [
        'contract_id',
        'deal_id',
        'num',
        'sequence',
        'date',
        'amount',
        'lump_rate',
        'lump_amount',
        'principal_after',
        'interest_annual_rate',
        'effective_annual_rate',
        'deadline',
        'schedule',
        'created_by',
    ];

    protected $casts = [
        'date' => 'date',
        'deadline' => 'date',
        'schedule' => 'array',
        'amount' => 'float',
        'lump_rate' => 'float',
        'lump_amount' => 'float',
        'principal_after' => 'float',
        'interest_annual_rate' => 'float',
        'effective_annual_rate' => 'float',
    ];

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }
}
