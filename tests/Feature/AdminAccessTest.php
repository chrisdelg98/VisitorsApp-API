<?php

namespace Tests\Feature;

use App\Models\Country;
use App\Models\Station;
use App\Models\User;
use App\Models\Visit;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminAccessTest extends TestCase
{
    use RefreshDatabase;

    private Country $sv;

    private Country $gt;

    protected function setUp(): void
    {
        parent::setUp();

        $this->sv = Country::create(['code' => 'SV', 'name' => 'El Salvador', 'timezone' => 'America/El_Salvador', 'is_active' => true]);
        $this->gt = Country::create(['code' => 'GT', 'name' => 'Guatemala', 'timezone' => 'America/Guatemala', 'is_active' => true]);
    }

    private function user(string $role, ?Country $country = null): User
    {
        return User::factory()->create(['role' => $role, 'country_id' => $country?->id]);
    }

    /** Real bearer token, so the whole Sanctum guard is exercised. */
    private function bearer(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($user->createToken('test')->plainTextToken);
    }

    public function test_only_global_admins_receive_station_keys(): void
    {
        $station = Station::factory()->create(['country_id' => $this->sv->id]);

        foreach (['super_admin', 'admin'] as $role) {
            $this->bearer($this->user($role))->getJson('/api/v1/admin/stations')
                ->assertOk()->assertJsonPath('data.0.api_key', $station->api_key);
        }

        foreach (['country_manager', 'viewer'] as $role) {
            $this->bearer($this->user($role, $this->sv))->getJson('/api/v1/admin/stations')
                ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.api_key', null);
        }
    }

    public function test_only_global_admins_create_stations(): void
    {
        foreach (['viewer' => 403, 'country_manager' => 403, 'admin' => 201, 'super_admin' => 201] as $role => $status) {
            $this->bearer($this->user($role, $this->sv))
                ->postJson('/api/v1/admin/stations', ['name' => 'N', 'code' => $role, 'pin' => (string) random_int(10000000, 99999999)])
                ->assertStatus($status);
        }
    }

    public function test_country_scoped_roles_only_see_their_country(): void
    {
        $own     = Visit::factory()->for(Station::factory()->create(['country_id' => $this->sv->id]))->create();
        $foreign = Visit::factory()->for(Station::factory()->create(['country_id' => $this->gt->id]))->create();
        $viewer  = $this->user('viewer', $this->sv);

        $this->bearer($viewer)->getJson('/api/v1/admin/visits')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', $own->id);
        $this->bearer($viewer)->getJson('/api/v1/admin/stats')->assertOk()->assertJsonPath('data.totals.total', 1);
        $this->bearer($viewer)->getJson('/api/v1/admin/stations')->assertOk()->assertJsonCount(1, 'data');
        $this->bearer($viewer)->getJson("/api/v1/admin/visits/{$own->id}")->assertOk();
        $this->bearer($viewer)->getJson("/api/v1/admin/visits/{$foreign->id}")->assertStatus(403);
        $this->bearer($viewer)->getJson("/api/v1/admin/stations/{$foreign->station_id}/device-logs")->assertStatus(403);

        $this->bearer($this->user('super_admin'))->getJson('/api/v1/admin/visits')->assertJsonPath('meta.total', 2);
    }

    public function test_scoped_user_without_country_sees_nothing(): void
    {
        Visit::factory()->create();

        $this->bearer($this->user('viewer'))->getJson('/api/v1/admin/visits')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_write_actions_follow_role_and_country(): void
    {
        $own     = Visit::factory()->for(Station::factory()->create(['country_id' => $this->sv->id, 'registered_at' => now()]))->create();
        $foreign = Visit::factory()->for(Station::factory()->create(['country_id' => $this->gt->id, 'registered_at' => now()]))->create();
        $viewer  = $this->user('viewer', $this->sv);
        $manager = $this->user('country_manager', $this->sv);

        foreach ([[$viewer, $own, 403], [$manager, $foreign, 403], [$manager, $own, 200]] as [$user, $visit, $status]) {
            $this->bearer($user)->patchJson("/api/v1/admin/visits/{$visit->id}/status", ['status' => 'completed'])->assertStatus($status);
            $this->bearer($user)->postJson("/api/v1/admin/stations/{$visit->station_id}/reset-device")->assertStatus($status);
        }
    }

    public function test_login_logout_and_generic_failure(): void
    {
        $user = $this->user('admin');

        $token = $this->postJson('/api/v1/admin/login', ['email' => $user->email, 'password' => 'password'])
            ->assertOk()
            ->assertJsonStructure(['data' => ['token', 'token_type', 'user' => ['id', 'name', 'email', 'role']]])
            ->json('data.token');

        foreach ([$user->email, 'nobody@example.test'] as $email) {
            $this->postJson('/api/v1/admin/login', ['email' => $email, 'password' => 'wrong-password'])
                ->assertStatus(401)->assertJsonPath('code', 'INVALID_CREDENTIALS');
        }

        $this->withToken($token)->postJson('/api/v1/admin/logout')->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/admin/me')->assertStatus(401);
    }

    /** The portal deactivates users straight in the database. */
    public function test_deactivated_user_loses_access_immediately(): void
    {
        $user = $this->user('super_admin');

        $this->bearer($user)->getJson('/api/v1/admin/me')->assertOk();
        User::whereKey($user->id)->update(['is_active' => false]);
        $this->bearer($user)->getJson('/api/v1/admin/me')->assertStatus(401);
    }

    public function test_tokens_expire(): void
    {
        $token = $this->user('admin')->createToken('test')->plainTextToken;

        $this->travel(23)->hours();
        $this->withToken($token)->getJson('/api/v1/admin/me')->assertOk();

        $this->app['auth']->forgetGuards();
        $this->travel(2)->hours();
        $this->withToken($token)->getJson('/api/v1/admin/me')->assertStatus(401);
    }

    public function test_password_change_ends_the_other_sessions(): void
    {
        $admin  = $this->user('super_admin');
        $target = $this->user('admin');
        $target->createToken('phone');
        $admin->createToken('other');

        $this->bearer($admin)->patchJson("/api/v1/admin/users/{$target->id}", ['password' => 'New.Password1'])
            ->assertOk()->assertJsonPath('meta.sessions_revoked', 1);
        $this->assertSame(0, $target->tokens()->count());

        $admin->tokens()->delete();
        $admin->createToken('other');
        $this->bearer($admin)->patchJson("/api/v1/admin/users/{$admin->id}", ['password' => 'New.Password1'])->assertOk();
        $this->assertSame(1, $admin->tokens()->count());
    }

    public function test_invalid_dates_are_a_validation_error(): void
    {
        $admin = $this->user('admin');

        $this->bearer($admin)->getJson('/api/v1/admin/stats?from=nonsense')->assertStatus(422);
        $this->bearer($admin)->getJson('/api/v1/admin/visits?to=nonsense')->assertStatus(422);
    }
}
