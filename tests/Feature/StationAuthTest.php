<?php

namespace Tests\Feature;

use App\Models\Station;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class StationAuthTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '11112222';

    private function station(array $attributes = []): Station
    {
        return Station::factory()->create([
            'pin'        => Hash::make(self::PIN),
            'pin_lookup' => Station::makePinLookup(self::PIN),
            ...$attributes,
        ]);
    }

    private function keyStatus(string $apiKey): int
    {
        return $this->getJson('/api/v1/station/me', ['X-API-Key' => $apiKey])->status();
    }

    public function test_pin_registers_the_tablet_and_returns_a_working_key(): void
    {
        $station = $this->station();

        $response = $this->postJson('/api/v1/auth/station', ['pin' => self::PIN, 'device_model' => 'Tab A9'])
            ->assertOk()
            ->assertJsonStructure(['success', 'data' => ['api_key', 'station' => ['id', 'code', 'name', 'location']]]);

        $station->refresh();
        $this->assertSame($station->api_key, $response->json('data.api_key'));
        $this->assertSame(64, strlen($station->api_key));
        $this->assertSame('Tab A9', $station->device_model);
        $this->assertSame('127.0.0.1', $station->registered_ip);
        $this->assertNull($station->device_imei);
        $this->assertSame(200, $this->keyStatus($station->api_key));
    }

    public function test_registering_a_new_tablet_cuts_off_the_previous_one(): void
    {
        $oldKey = $this->station()->api_key;

        $newKey = $this->postJson('/api/v1/auth/station', ['pin' => self::PIN])->assertOk()->json('data.api_key');

        $this->assertNotSame($oldKey, $newKey);
        $this->assertSame(401, $this->keyStatus($oldKey));
        $this->assertSame(200, $this->keyStatus($newKey));
    }

    public function test_a_registered_station_rejects_a_second_tablet_and_keeps_its_key(): void
    {
        $station = $this->station(['registered_at' => now()]);

        $this->postJson('/api/v1/auth/station', ['pin' => self::PIN])
            ->assertStatus(401)
            ->assertJsonPath('code', 'STATION_ALREADY_REGISTERED');

        $this->assertSame(200, $this->keyStatus($station->api_key));
    }

    public function test_wrong_pin_and_inactive_station_are_rejected(): void
    {
        $this->station(['is_active' => false]);

        foreach ([self::PIN, '99998888'] as $pin) {
            $this->postJson('/api/v1/auth/station', ['pin' => $pin])
                ->assertStatus(401)
                ->assertJsonPath('code', 'STATION_INVALID');
        }
    }

    public function test_logout_keeps_the_key_so_queued_visits_can_finish_uploading(): void
    {
        $station = $this->station(['registered_at' => now()]);

        $this->postJson('/api/v1/station/logout', [], ['X-API-Key' => $station->api_key])->assertOk();

        $this->assertNull($station->fresh()->registered_at);
        $this->assertSame(200, $this->keyStatus($station->api_key));
    }

    public function test_admin_reset_revokes_the_key_immediately(): void
    {
        $station = $this->station(['registered_at' => now()]);
        $oldKey  = $station->api_key;

        $station->unregisterDevice('admin_reset');

        $this->assertSame(401, $this->keyStatus($oldKey));
    }
}
