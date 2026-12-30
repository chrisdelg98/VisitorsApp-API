<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasApiTokens, HasFactory, Notifiable;

    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'is_active',
        'country_id',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'is_active'         => 'boolean',
        ];
    }

    public function country(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    /** Same rule as the portal: everyone but `viewer` can modify data. */
    public function canWrite(): bool
    {
        return in_array($this->role, ['super_admin', 'admin', 'country_manager'], true);
    }

    /** Station credentials and creation are for global admins only. */
    public function canManageStations(): bool
    {
        return in_array($this->role, ['super_admin', 'admin'], true);
    }

    /**
     * True when the user may only see their own country. Any role that is not a
     * global admin is scoped; without a country assigned they see nothing.
     */
    public function hasCountryScope(): bool
    {
        return ! $this->canManageStations();
    }
}
