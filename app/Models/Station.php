<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Station extends Model
{
    use HasFactory, HasUuids;

    protected $fillable = [
        'name',
        'location',
        'country_id',
        'latitude',
        'longitude',
        'code',
        'api_key',
        'pin',
        'pin_lookup',
        'is_active',
        'device_imei',
        'device_android_id',
        'device_model',
        'registered_ip',
        'registered_at',
    ];

    protected $casts = [
        'is_active'     => 'boolean',
        'registered_at' => 'datetime',
    ];

    protected $hidden = [
        'api_key',
        'pin',
        'pin_lookup',
    ];

    public static function makePinLookup(string $pin): string
    {
        return hash_hmac('sha256', $pin, (string) config('app.key'));
    }

    /** Stations the given admin is allowed to see. */
    public function scopeVisibleTo(Builder $query, User $user): Builder
    {
        if (! $user->hasCountryScope()) {
            return $query;
        }

        return $user->country_id === null
            ? $query->whereRaw('1 = 0')
            : $query->where('country_id', $user->country_id);
    }

    public function country(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class);
    }

    public function deviceLogs(): HasMany
    {
        return $this->hasMany(StationDeviceLog::class)->latest();
    }

    /**
     * Save current device data to log and clear device registration.
     * $by: 'device_logout' | 'admin_reset'
     *
     * An admin reset also replaces the api_key, cutting the old tablet off right
     * away. A device logout keeps it until the next registration, so visits the
     * tablet still had queued offline can finish uploading.
     */
    public function unregisterDevice(string $by): void
    {
        if ($this->registered_at === null) {
            return;
        }

        $snapshot = [
            'station_id'        => $this->id,
            'device_imei'       => $this->device_imei,
            'device_android_id' => $this->device_android_id,
            'device_model'      => $this->device_model,
            'registered_ip'     => $this->registered_ip,
            'registered_at'     => $this->registered_at,
            'unregistered_by'   => $by,
            'unregistered_at'   => now(),
        ];

        // Clear first — logout must always succeed even if the log table is missing
        $this->update([
            'device_imei'       => null,
            'device_android_id' => null,
            'device_model'      => null,
            'registered_ip'     => null,
            'registered_at'     => null,
            ...($by === 'admin_reset' ? ['api_key' => Str::random(64)] : []),
        ]);

        try {
            StationDeviceLog::create($snapshot);
        } catch (\Throwable) {
            // Non-critical — registration is already cleared above
        }
    }
}
