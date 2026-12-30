<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Admin-scoped station representation. The api_key grants full tablet access,
 * so only admin and super_admin receive it; other roles get null.
 * Only used inside /v1/admin/* routes.
 */
class AdminStationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'            => $this->id,
            'name'          => $this->name,
            'location'      => $this->location,
            'code'          => $this->code,
            'api_key'       => $request->user()?->canManageStations() ? $this->getAttribute('api_key') : null,
            'is_active'     => (bool) $this->is_active,
            'is_registered' => $this->registered_at !== null,
            'registered_at' => $this->registered_at?->toIso8601String(),
            'device_model'  => $this->device_model,
            'registered_ip' => $this->registered_ip,
            'created_at'    => $this->created_at?->toIso8601String(),
            'updated_at'    => $this->updated_at?->toIso8601String(),
        ];
    }
}
