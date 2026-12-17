<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

class Client extends Model
{
    use HasFactory;
    use SoftDeletes;

    protected $fillable = [
        'type', // individual | legal

        'name',
        'surname',
        'middle_name',
        'passport_series',
        'passport_validity',
        'passport_issued',
        'date_of_birth',
        'social_card_number',
        'bank_client_id',
        'residency_status',
        'residency_country',

        'company_name',
        'legal_form',
        'tax_number',
        'state_register_number',
        'activity_field',
        'director_name',
        'accountant_info',
        'internal_code',

        'email',
        'phone',
        'additional_phone',
        'country',
        'city',
        'street',
        'building',
        'website',

        'bank_name',
        'account_number',
        'card_number',
        'iban',
        'swift_code',

        'has_contract',
        'date',
        'classification_id',
        'acra_classification_id',
        'fico_score',
        'fico_score_date',
        'is_linked_to_company',
        'is_company_employee',
        'status',
        'region_code',

        'gender',
        'document_type',
        'is_married',

        'legal_country', 'legal_province', 'legal_community',
        'legal_settlement', 'legal_street_building', 'legal_zip_code',

        'actual_country', 'actual_province', 'actual_community',
        'actual_settlement', 'actual_street_building', 'actual_zip_code',

    ];
    protected $casts = [
        'has_contract'      => 'boolean',
        'date'              => 'date:d-m-Y',
        'passport_validity' => 'date:d-m-Y',
        'date_of_birth'     => 'date:d-m-Y',
        'is_linked_to_company' => 'boolean',
        'is_company_employee'  => 'boolean',
        'is_married'           => 'boolean',
        'fico_score'           => 'integer',
        'fico_score_date'      => 'date:Y-m-d',
        'email_verified_at'    => 'datetime',
    ];

    /**
     * C16-2: every client endpoint (show, list, search) carries the same
     * email_verified flag next to email_verified_at.
     */
    protected $appends = ['email_verified'];

    public function getEmailVerifiedAttribute(): bool
    {
        return ($this->attributes['email_verified_at'] ?? null) !== null;
    }


    protected static function boot()
    {
        parent::boot();
        // A verified e-mail stays verified only for that address: a new address
        // (or none) needs its own code (ClientEmailVerificationService).
        static::saving(function (Client $client) {
            if ($client->exists && $client->isDirty('email') && !$client->isDirty('email_verified_at')) {
                $old = strtolower(trim((string) $client->getOriginal('email')));
                $new = strtolower(trim((string) $client->email));
                if ($old !== $new) {
                    $client->email_verified_at = null;
                }
            }
        });
        // C16-1(b) (owner decision 2026-12-17): removing or changing an e-mail is
        // allowed but logged, since a client with no e-mail is paid out without a
        // code. Logs/filter: action client_email_removed / client_email_changed.
        static::updated(function (Client $client) {
            $old = trim((string) $client->getOriginal('email'));
            $new = trim((string) $client->email);
            if (strtolower($old) === strtolower($new)) {
                return;
            }
            $wasVerified = $client->getOriginal('email_verified_at') !== null;
            $description = $new === ''
                ? "Client #{$client->id}: e-mail removed (was {$old}, " . ($wasVerified ? 'verified' : 'not verified') . ')'
                : "Client #{$client->id}: e-mail changed from " . ($old === '' ? '(none)' : $old) . " to {$new}"
                    . ($old === '' ? '' : ' (' . ($wasVerified ? 'was verified' : 'was not verified') . ')');

            app(\App\Services\ActivityService::class)->log(
                $new === '' ? 'client_email_removed' : 'client_email_changed',
                $description,
                self::class,
                $client->id
            );
        });
        static::created(function ($client) {
            $pawnshopId = auth()->user()->pawnshop_id ?? 1;
            if ($pawnshopId) {
                ClientPawnshop::firstOrCreate([
                    'client_id' => $client->id,
                    'pawnshop_id' => $pawnshopId,
                ]);
            }
        });
        // CU3 (owner: clients are shared by all branches): no link on every update.
        // Any save — the nightly classification job included, with no user, so
        // `?? 1` — linked the client to a branch. A branch is linked when it creates
        // the client (above) or edits it by hand (ClientControllerNew::updateClientData).
    }

    /**
     * Money is not disbursed to a client whose e-mail is filled in but not verified.
     * A client with no e-mail is not blocked.
     */
    public function emailBlocksDisbursement(): bool
    {
        return trim((string) $this->email) !== '' && $this->email_verified_at === null;
    }

    public function pawnshopClients(): HasMany
    {
        return $this->hasMany(ClientPawnshop::class, 'client_id');
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    public function completedContracts(){
        return $this->contracts()->where('status','completed');
    }

    public function activeContracts(){
        return $this->contracts()->where('status','initial')->provided();
    }
    public function sales(): HasMany
    {
        return $this->hasMany(Contract::class, 'seller_id');
    }
    public function pledgedContracts(): HasMany
    {
        return $this->hasMany(Contract::class, 'pledgee_id');
    }
    public function files(){
        return $this->morphMany(File::class,'fileable');
    }

    public function allFiles(): HasMany
    {
        return $this->hasMany(File::class, 'client_id');
    }
    public function deals(): HasMany
    {
        return $this->hasMany(Deal::class);
    }
    public function scopeFilterByClient($query, $filters)
    {
        if (!empty($filters['id'])) {
            $query->whereRaw("CAST(id AS CHAR) LIKE ?", [$filters['id'] . '%']);
        }

        if (!empty($filters['name'])) {
            $query->where('name', 'LIKE', '%' . $filters['name'] . '%');
        }

        if (!empty($filters['surname'])) {
            $query->where('surname', 'LIKE', '%' . $filters['surname'] . '%');
        }

        if (!empty($filters['patronymic'])) {
            $query->where('middle_name', 'LIKE', '%' . $filters['patronymic'] . '%');
        }

        $passport = $filters['passport'] ?? $filters['passport_series'] ?? null;
        if (!empty($passport)) {
            $query->where('passport_series', 'LIKE', '%' . $passport . '%');
        }

        if (!empty($filters['type']) && in_array($filters['type'], ['individual', 'legal'], true)) {
            $query->where('type', $filters['type']);
        }

        // Based on real contracts; the `has_contract` column only marks client vs non-client.
        if (isset($filters['has_contract']) && $filters['has_contract'] !== '') {
            filter_var($filters['has_contract'], FILTER_VALIDATE_BOOLEAN)
                ? $query->whereHas('contracts')
                : $query->whereDoesntHave('contracts');
        }

        if (!empty($filters['open_contract']) && filter_var($filters['open_contract'], FILTER_VALIDATE_BOOLEAN)) {
            $query->whereHas('contracts', fn($q) => $q->where('status', 'initial')->provided());
        }

        $filters['start_date'] = $filters['start_date'] ?? $filters['date_from'] ?? null;
        $filters['end_date'] = $filters['end_date'] ?? $filters['date_to'] ?? null;

        if (!empty($filters['phone'])) {
            $query->where(function ($q) use ($filters) {
                $q->where('phone', 'LIKE', '%' . $filters['phone'] . '%')
                    ->orWhere('additional_phone', 'LIKE', '%' . $filters['phone'] . '%');
            });
        }
        if (!empty($filters['start_date'])) {
            $filters['start_date'] = Carbon::parse($filters['start_date'])->format('Y-m-d');
        }

        if (!empty($filters['end_date'])) {
            $filters['end_date'] = Carbon::parse($filters['end_date'])->format('Y-m-d');
        }

        if (!empty($filters['start_date']) && !empty($filters['end_date'])) {
            $query->whereBetween('date', [$filters['start_date'], $filters['end_date']]);
        } elseif (!empty($filters['start_date'])) {
            $query->where('date', '>=', $filters['start_date']);
        } elseif (!empty($filters['end_date'])) {
            $query->where('date', '<=', $filters['end_date']);
        }
        return $query;
    }
    public function getCodeAttribute()
    {
        return $this->type === 'individual'
            ? ($this->social_card_number ?? null)
            : ($this->tax_number ?? null);
    }

    public function getDisplayNameAttribute()
    {
        return $this->type === 'legal'
            ? ($this->company_name ?? '')
            : trim(($this->name ?? '') . ' ' . ($this->surname ?? ''));
    }
    public function classification(): BelongsTo
    {
        return $this->belongsTo(ClientClassification::class, 'classification_id');
    }
    public function acraClassification(): BelongsTo
    {
        return $this->belongsTo(ClientClassification::class, 'acra_classification_id');
    }

    public function guaranteedContracts(): BelongsToMany
    {
        return $this->belongsToMany(Contract::class, 'contract_guarantors');
    }

}
