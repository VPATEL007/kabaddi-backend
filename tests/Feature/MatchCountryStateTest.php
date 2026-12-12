<?php

namespace Tests\Feature;

use App\Models\GameMatch;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Passport\Passport;
use Tests\TestCase;

/** Create / update match store country and state and return them. */
class MatchCountryStateTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        // PHP 8.6 deprecation in this Laravel class becomes an exception in the first request otherwise.
        @class_exists(\Illuminate\Session\ArraySessionHandler::class);

        parent::setUp();
        Passport::actingAs(User::factory()->create());
    }

    public function test_create_and_update_store_country_and_state(): void
    {
        $created = $this->postJson('/api/match', [
            'title' => 'Tigers vs Lions',
            'country' => 'India',
            'state' => 'Gujarat',
            'status' => 'upcoming',
        ])->assertOk();

        $id = $created->json('data.id');
        $created->assertJsonPath('data.country', 'India')->assertJsonPath('data.state', 'Gujarat');
        $this->assertSame(['India', 'Gujarat'], [GameMatch::find($id)->country, GameMatch::find($id)->state]);

        $this->postJson("/api/match/{$id}", ['country' => 'India', 'state' => 'Maharashtra'])->assertOk();
        $this->assertSame('Maharashtra', GameMatch::find($id)->state);

        $this->getJson("/api/match/{$id}")
            ->assertJsonPath('data.country', 'India')
            ->assertJsonPath('data.state', 'Maharashtra');
    }

    public function test_country_and_state_are_optional(): void
    {
        $id = $this->postJson('/api/match', ['title' => 'No location', 'status' => 'upcoming'])
            ->assertOk()
            ->assertJsonPath('data.country', null)
            ->json('data.id');

        $this->assertNull(GameMatch::find($id)->state);
    }
}
