<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Laravel\Passport\Passport;
use Tests\TestCase;

/**
 * API errors are JSON, never a 302 redirect, even when the client sends no "Accept: application/json"
 * (the mobile app sends none). Without the header the status is a real error code, because the app
 * treats any 200 as success. With the header the response is unchanged (200 + success: false).
 */
class ApiErrorResponseTest extends TestCase
{
    use RefreshDatabase;

    private array $tournament = [
        'name' => 'Test Tournament',
        'start_date' => 'December 9, 2026',
        'end_date' => 'December 25, 2026',
        'status' => 'upcoming',
    ];

    protected function setUp(): void
    {
        // PHP 8.6 deprecation in this Laravel class becomes an exception in the first request otherwise.
        @class_exists(\Illuminate\Session\ArraySessionHandler::class);

        parent::setUp();
        Passport::actingAs(User::factory()->create());
    }

    public function test_validation_error_without_accept_header_is_json_422_not_a_redirect(): void
    {
        // e.g. a banner the rules do not allow (webp / heic from a phone gallery)
        $response = $this->call('POST', '/api/tournament', $this->tournament, [], [
            'banner' => UploadedFile::fake()->image('banner.webp'),
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Validation error')
            ->assertJsonStructure(['errors' => ['banner']]);
    }

    public function test_body_not_sent_as_json_gives_json_422_not_a_redirect(): void
    {
        // Postman "raw → Text": the JSON body is not parsed, so name looks missing.
        $response = $this->call('POST', '/api/tournament', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($this->tournament));

        $response->assertStatus(422)->assertJsonPath('errors.name.0', 'The name field is required.');
    }

    public function test_with_accept_header_the_response_is_unchanged(): void
    {
        $this->postJson('/api/tournament', ['banner' => UploadedFile::fake()->image('b.webp')] + $this->tournament)
            ->assertStatus(200)
            ->assertJsonPath('success', false)
            ->assertJsonPath('message', 'Validation error');
    }

    public function test_valid_request_still_succeeds(): void
    {
        $this->call('POST', '/api/tournament', $this->tournament, [], ['banner' => UploadedFile::fake()->image('b.jpg')])
            ->assertStatus(200)
            ->assertJsonPath('data.name', 'Test Tournament');
    }

    public function test_not_found_without_accept_header_is_json_404(): void
    {
        $this->call('GET', '/api/tournament/999999')
            ->assertStatus(404)
            ->assertJsonPath('success', false);

        $this->call('GET', '/api/no-such-route')
            ->assertStatus(404)
            ->assertJsonPath('success', false);
    }

    public function test_wrong_method_without_accept_header_is_json_405(): void
    {
        $this->call('GET', '/api/tournament')
            ->assertStatus(405)
            ->assertJsonPath('success', false);
    }
}
