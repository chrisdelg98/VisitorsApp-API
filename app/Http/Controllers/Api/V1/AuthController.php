<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\StationAuthRequest;
use App\Models\Station;
use App\Support\AuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;

class AuthController extends Controller
{
    /**
     * POST /v1/auth/station
     * Activate a tablet by PIN. One-time registration per station.
     * Public — protected by strict rate limit (10/10 min/IP).
     *
     * Every registration issues a fresh api_key, so whatever tablet held the
     * station before (lost, stolen, replaced) stops working at that moment.
     */
    public function station(StationAuthRequest $request): JsonResponse
    {
        $lookup = Station::makePinLookup($request->string('pin'));

        $station = Station::where('pin_lookup', $lookup)
            ->where('is_active', true)
            ->first();

        if (! $station) {
            AuditLogger::log('tablet.station.auth_failed', $request, ['reason' => 'invalid_pin']);

            return response()->json([
                'success' => false,
                'message' => 'PIN is invalid or station is inactive.',
                'code'    => 'STATION_INVALID',
            ], 401);
        }

        // Conditional update: two tablets racing with the same PIN cannot both win.
        $apiKey     = Str::random(64);
        $registered = Station::whereKey($station->id)
            ->whereNull('registered_at')
            ->update([
                'api_key'           => $apiKey,
                'device_imei'       => $request->input('device_imei') ?: null,
                'device_android_id' => $request->input('device_android_id') ?: null,
                'device_model'      => $request->input('device_model') ?: null,
                'registered_ip'     => $request->input('device_ip') ?: $request->ip(),
                'registered_at'     => now(),
            ]);

        if ($registered === 0) {
            AuditLogger::log('tablet.station.auth_failed', $request, [
                'reason'       => 'already_registered',
                'station_id'   => (string) $station->id,
                'station_code' => (string) $station->code,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'This station is already registered to a device. Contact your administrator to reset it.',
                'code'    => 'STATION_ALREADY_REGISTERED',
            ], 401);
        }

        AuditLogger::log('tablet.station.registered', $request, [
            'station_id'   => (string) $station->id,
            'station_code' => (string) $station->code,
        ]);

        return response()->json([
            'success' => true,
            'data'    => [
                'api_key' => $apiKey,
                'station' => [
                    'id'       => $station->id,
                    'code'     => $station->code,
                    'name'     => $station->name,
                    'location' => $station->location,
                ],
            ],
        ]);
    }
}
