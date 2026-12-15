<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ClientEmailVerification extends Model
{
    protected $fillable = [
        'client_id',
        'email',
        'code_hash',
        'expires_at',
        'attempts',
        'verified_at',
        'sent_by',
    ];

    protected $hidden = ['code_hash'];

    protected $casts = [
        'expires_at'  => 'datetime',
        'verified_at' => 'datetime',
        'attempts'    => 'integer',
    ];
}
