<?php

namespace App\Models;

use App\Enums\SsoRole;
// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<\Database\Factories\UserFactory> */
    use HasFactory, Notifiable;

    // Set only by current SSO authorization. Never hydrate authority from saved metadata.
    private ?SsoRole $currentSsoRole = null;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'office_id',
        'is_active',
        'sso_uuid',
        'sso_position',
        'sso_position_id',
        'sso_role',
        'last_sso_login_at',
        'selected_year',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_active' => 'boolean',
            'last_sso_login_at' => 'datetime',
            'selected_year' => 'integer',
            'reminder_days' => 'integer',
            'sso_position_id' => 'integer',
        ];
    }

    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    public function canProcessTransactions(): bool
    {
        return $this->is_active && $this->currentSsoRole?->canProcess()
            && $this->office?->is_active && $this->office?->sso_id !== null;
    }

    public function canAdminister(): bool
    {
        return $this->is_active && $this->currentSsoRole?->canAdminister();
    }

    public function currentSsoRole(): ?SsoRole
    {
        return $this->currentSsoRole;
    }

    public function setCurrentSsoRole(?SsoRole $role): static
    {
        $this->currentSsoRole = $role;

        return $this;
    }

    public function procurements()
    {
        return $this->hasMany(Procurement::class, 'created_by_user_id');
    }
}
