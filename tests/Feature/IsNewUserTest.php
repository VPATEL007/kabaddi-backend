<?php

namespace Tests\Feature;

use App\DTO\Auth\AuthResponseDTO;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/** is_new stays true until the user has saved both a full name and a role. */
class IsNewUserTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // PHP 8.6 deprecation in this Laravel class becomes an exception in the first request otherwise.
        @class_exists(\Illuminate\Session\ArraySessionHandler::class);

        parent::setUp();
    }

    private function loginIsNew(User $user): bool
    {
        return AuthResponseDTO::make(['user' => $user, 'token' => 't'])['is_new'];
    }

    private function profile(User $user, array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Test Player',
            'phone' => $user->phone,
            'dob' => '2000/01/02',
            'state' => 'Gujarat',
            'country' => 'India',
            'role' => 'Raider',
        ];
    }

    public function test_is_new_until_name_and_role_are_saved(): void
    {
        $created = User::create(['phone' => '9876543210']);
        $this->assertTrue($this->loginIsNew($created)); // first login: role not loaded yet

        $user = $created->fresh();
        $this->assertSame('all-rounder', $user->role); // column default, not a choice
        $this->assertTrue($this->loginIsNew($user));

        $user->update(['fullname' => 'Test Player']);
        $this->assertTrue($this->loginIsNew($user->fresh()), 'name only');

        $user->update(['fullname' => null, 'role' => 'Raider']);
        $this->assertTrue($this->loginIsNew($user->fresh()), 'role only');

        $user->update(['fullname' => 'Test Player']);
        $this->assertFalse($this->loginIsNew($user->fresh()), 'both');
    }

    public function test_refresh_returns_is_new_and_it_turns_false_after_the_profile_is_saved(): void
    {
        $user = User::create(['phone' => '9876543210'])->fresh();
        Passport::actingAs($user);

        $this->postJson('/api/refresh')->assertOk()
            ->assertJsonPath('data.is_valid', true)->assertJsonPath('data.is_new', true);

        // A rejected profile keeps is_new true.
        $this->call('POST', '/api/players/update', $this->profile($user, ['state' => '']))->assertStatus(422);
        $this->postJson('/api/refresh')->assertJsonPath('data.is_new', true);

        $this->call('POST', '/api/players/update', $this->profile($user))->assertOk();
        $this->postJson('/api/refresh')->assertJsonPath('data.is_new', false);
    }

    public function test_refresh_without_a_valid_token(): void
    {
        $this->postJson('/api/refresh')->assertOk()
            ->assertJsonPath('data.is_valid', false)->assertJsonPath('data.is_new', false)
            ->assertJsonPath('data.user', null);
    }

    public function test_refresh_returns_the_same_user_object_as_login(): void
    {
        $user = User::create(['phone' => '9876543210'])->fresh();
        Passport::actingAs($user);
        $loginUser = fn() => AuthResponseDTO::make(['user' => $user->fresh(), 'token' => 't'])['user'];

        $this->assertSame($loginUser(), $this->postJson('/api/refresh')->assertOk()->json('data.user'));

        $this->call('POST', '/api/players/update', $this->profile($user))->assertOk();
        $this->postJson('/api/refresh')->assertJsonPath('data.user.name', 'Test Player');
        $this->assertSame($loginUser(), $this->postJson('/api/refresh')->json('data.user'));
    }

    public function test_role_is_accepted_in_any_letter_case_but_must_be_a_known_role(): void
    {
        $user = User::create(['phone' => '9876543210'])->fresh();
        Passport::actingAs($user);

        $this->call('POST', '/api/players/update', $this->profile($user, ['role' => 'all-rounder']))
            ->assertOk()->assertJsonPath('data.role', 'All-Rounder');
        $this->assertFalse($this->loginIsNew($user->fresh()));

        $this->call('POST', '/api/players/update', $this->profile($user, ['role' => 'Goalkeeper']))
            ->assertStatus(422)->assertJsonStructure(['errors' => ['role']]);
    }
}
