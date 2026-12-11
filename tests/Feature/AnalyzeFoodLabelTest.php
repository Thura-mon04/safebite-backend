<?php

namespace Tests\Feature;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class AnalyzeFoodLabelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.fallback_model' => 'gemini-3.8-flash',
        ]);
    }

    public function test_it_returns_structured_label_data_from_gemini(): void
    {
        $labelData = [
            'product_name' => 'Snack', 'brand' => null, 'serving_size' => '30g', 'servings_per_container' => null,
            'nutrition' => ['calories' => '120'], 'ingredients' => [['original_name' => 'sugar', 'myanmar_explanation' => 'သကြား']], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'country_of_origin' => null, 'unreadable_fields' => [], 'warnings' => [],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ], 200)]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')])
            ->assertOk()->assertJsonPath('success', true)->assertJsonPath('data.product_name', 'Snack')
            ->assertJsonPath('data.ingredients.0.original_name', 'sugar')
            ->assertJsonPath('data.ingredients.0.myanmar_explanation', 'သကြား');
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com')
            && isset($request['contents'])
            && isset($request['generationConfig']['responseJsonSchema'])
            && $request->hasHeader('x-goog-api-key', 'test-key')
            && ! str_contains($request->url(), 'key='));
    }

    public function test_it_retries_a_transient_gemini_connection_failure(): void
    {
        $labelData = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        $successResponse = ['candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]]];
        $attempts = 0;
        Http::fake(function (Request $request) use (&$attempts, $successResponse) {
            $attempts++;
            if ($attempts === 1) {
                throw new ConnectionException('simulated connection failure');
            }

            return Http::response($successResponse, 200);
        });

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')])
            ->assertOk();

        $this->assertSame(2, $attempts);
    }

    public function test_it_rejects_missing_or_unsupported_images(): void
    {
        $this->postJson('/api/analyze-food-label')->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->create('label.gif', 10, 'image/gif')])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->postJson('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
            'dietary_preferences' => ['not_a_supported_preference'],
        ])->assertUnprocessable()->assertJsonValidationErrors('dietary_preferences.0');
    }

    public function test_it_flags_salt_when_the_user_selected_low_salt(): void
    {
        $labelData = [
            'nutrition' => ['sodium' => '180mg'],
            'ingredients' => [['original_name' => 'salt', 'myanmar_explanation' => 'ဆား']],
            'additives' => [],
            'allergens' => [],
            'health_concerns' => [],
            'unreadable_fields' => [],
            'warnings' => [],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ], 200)]);

        $this->postJson('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
            'dietary_preferences' => ['low_salt'],
        ])->assertOk()
            ->assertJsonPath('data.health_concerns.0.preference_key', 'low_salt')
            ->assertJsonPath('data.health_concerns.0.status', 'needs_review')
            ->assertJsonPath('data.health_concerns.0.evidence.0', 'Salt is listed as an ingredient: salt');

        Http::assertSent(fn (Request $request): bool => str_contains(
            $request['contents'][0]['parts'][0]['text'],
            '"dietary_preferences":["low_salt"]',
        ));
    }

    public function test_it_handles_gemini_errors_and_invalid_json(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => 'quota'], 429)
            ->push(['candidates' => [['content' => ['parts' => [['text' => 'not json']]]]]], 200)]);
        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])->assertStatus(429)->assertJson(['success' => false]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])->assertStatus(502);
    }

    public function test_it_uses_the_fallback_model_after_primary_is_unavailable(): void
    {
        $data = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        $successResponse = ['candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]]];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['status' => 'UNAVAILABLE']], 503)
            ->push($successResponse, 200)]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])->assertOk();
        Http::assertSentCount(2);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'models/gemini-3.8-flash:generateContent'));
    }

    public function test_it_returns_a_gateway_error_if_both_models_are_unavailable(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['status' => 'UNAVAILABLE']], 503)
            ->push(['error' => ['status' => 'UNAVAILABLE']], 503)]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])->assertStatus(502);
        Http::assertSentCount(2);
    }

    public function test_it_reports_missing_gemini_configuration(): void
    {
        config(['services.gemini.api_key' => null]);
        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.webp')])->assertStatus(503);
    }

    public function test_it_returns_a_retryable_json_response_when_rate_limited(): void
    {
        $data = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        Http::fake(['*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]],
        ], 200)]);

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.25'])
                ->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
                ->assertOk();
        }

        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.25'])
            ->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertStatus(429)
            ->assertJsonPath('success', false)
            ->assertHeader('Retry-After');
    }

    public function test_it_allows_the_local_vite_origin_through_cors(): void
    {
        $this->call('OPTIONS', '/api/analyze-food-label', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
    }
}
