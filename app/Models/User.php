<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;
use Spatie\Permission\Traits\HasRoles;
use Tymon\JWTAuth\Contracts\JWTSubject;

class User extends Authenticatable implements JWTSubject
{
    use HasApiTokens, HasFactory,HasRoles, Notifiable, SoftDeletes;

    /**
     * The attributes that are mass assignable.
     *
     * @var array<int, string>
     */
    protected $fillable = [
        'name',
        'surname',
        'middle_name',
        'tel',
        'email',
        'password',
        'pawnshop_id',
        'role',
        'position',
        'start_work'
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var array<int, string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    public function getJWTIdentifier()
    {
        return $this->getKey();
    }

    /**
     * Return a key value array, containing any custom claims to be added to the JWT.
     *
     * @return array
     */
    public function getJWTCustomClaims()
    {
        // CU7: ties the token to the password it was issued under; EnsureTokenFresh
        // rejects it once the password changes.
        return ['pwd' => $this->passwordFingerprint()];
    }

    /**
     * CU7: a short keyed digest of the password hash. Neither the password nor its
     * hash can be read from it, and it changes whenever the password does.
     */
    public function passwordFingerprint(): string
    {
        return substr(hash_hmac('sha256', (string) $this->password, (string) config('app.key')), 0, 16);
    }
    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        // Not fillable on purpose: set only through forceFill (UserService / changePassword).
        'must_change_password' => 'boolean',
    ];
  //  protected $with = ['pawnshop', 'config'];

    public function pawnshop(){
        return $this->belongsTo(Pawnshop::class);
    }

    public function contracts(){
        return $this->hasMany(Contract::class);
    }

    public function config(){
        return $this->hasOne(PawnshopConfig::class,'pawnshop_id','pawnshop_id');
    }
    public function files(){
        return $this->morphMany(File::class,'fileable');
    }
}
