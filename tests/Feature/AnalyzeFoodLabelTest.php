<?php

namespace Tests\Feature;

use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Mockery;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class AnalyzeFoodLabelTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.gemini.api_key' => 'test-key',
            'services.gemini.model' => 'gemini-3.5-flash-lite',
            'services.gemini.timeout' => 30,
        ]);
        Http::preventStrayRequests();
    }

    public function test_it_returns_structured_label_data_from_gemini(): void
    {
        $labelData = [
            'product_name' => 'Snack', 'brand' => null, 'serving_size' => '30g', 'servings_per_container' => null,
            'nutrition' => ['calories' => '120', 'total_sugars' => '0g'], 'ingredients' => [['original_name' => 'sugar', 'myanmar_explanation' => 'သကြား']], 'additives' => [], 'allergens' => [],
            'health_concerns' => [['preference_key' => 'milk', 'status' => 'unable_to_assess', 'evidence' => [], 'message_my' => 'မသေချာပါ။']],
            'country_of_origin' => null, 'unreadable_fields' => ['sodium'], 'warnings' => ['Sodium is unreadable.'],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ], 200)]);

        $expectedData = $labelData;
        $expectedData['e_number_details'] = [];
        $expectedData['expiry_date_text'] = null;
        $expectedData['expiry_date'] = null;
        $expectedData['expiry_status'] = 'unknown';
        $expectedData['expiry_alert'] = null;
        $expectedData['nutrition'] = [
            'calories' => '120', 'total_fat' => null, 'saturated_fat' => null, 'trans_fat' => null,
            'cholesterol' => null, 'sodium' => null, 'total_carbohydrates' => null,
            'dietary_fiber' => null, 'total_sugars' => '0g', 'added_sugars' => null, 'protein' => null,
        ];

        $this->post('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
            'dietary_preferences' => ['vegan'],
            'allergens_to_avoid' => ['milk'],
        ], ['Accept' => 'application/json'])
            ->assertOk()->assertExactJson(['success' => true, 'data' => $expectedData]);

        Http::assertSentCount(1);
        Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'generativelanguage.googleapis.com')
            && isset($request['contents'])
            && isset($request['generationConfig']['responseJsonSchema'])
            && isset($request['generationConfig']['responseJsonSchema']['properties']['expiry_date'])
            && $request->hasHeader('x-goog-api-key', 'test-key')
            && str_contains($request['contents'][0]['parts'][0]['text'], '"dietary_preferences":["vegan"]')
            && str_contains($request['contents'][0]['parts'][0]['text'], '"allergens_to_avoid":["milk"]')
            && str_contains($request['contents'][0]['parts'][0]['text'], 'E120 (cochineal, carminic acid, carmine)')
            && str_contains($request['contents'][0]['parts'][0]['text'], 'mark vegan and vegetarian preferences as needs_review')
            && str_contains($request['contents'][0]['parts'][0]['text'], 'E124 (Cochineal Red A) and E132 (Indigo Carmine) are different colours')
            && str_contains($request['contents'][0]['parts'][0]['text'], 'if the visible label does not establish whether it fits a selected preference, use unable_to_assess')
            && str_contains($request['contents'][0]['parts'][0]['text'], 'Never guess a date or treat manufacture, production, packing, best-before dates or batch codes as expiry dates')
            && ! str_contains($request->url(), 'key='));
    }

    #[TestWith(['2025-05-09', 'expired', 'ဤထုတ်ကုန်သည် သက်တမ်းကုန်ဆုံးနေပါသည်။ မစားသုံးပါနှင့်။', ['This product has expired. Do not consume it.']])]
    #[TestWith(['2025-05-10', 'not_expired', null, []])]
    #[TestWith(['2025-05-11', 'not_expired', null, []])]
    public function test_it_assesses_expiry_dates_and_warns_against_consuming_expired_food(string $date, string $status, ?string $alert, array $warnings): void
    {
        $this->travelTo(now()->setDate(2025, 5, 10)->setTime(12, 0));
        $labelData = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => [], 'warnings' => [], 'expiry_date_text' => 'EXP '.$date, 'expiry_date' => $date,
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ])]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')])
            ->assertOk()
            ->assertJsonPath('data.expiry_date_text', 'EXP '.$date)
            ->assertJsonPath('data.expiry_date', $date)
            ->assertJsonPath('data.expiry_status', $status)
            ->assertJsonPath('data.expiry_alert', $alert)
            ->assertJsonPath('data.warnings', $warnings);
    }

    #[TestWith(['EXP 03/04/2025', null])]
    #[TestWith(['EXP 2025-02-30', '2025-02-30'])]
    #[TestWith(['EXP 05/2025', '2025-05'])]
    #[TestWith([null, '2025-05-09'])]
    public function test_it_does_not_assess_missing_ambiguous_or_invalid_expiry_dates(?string $text, ?string $date): void
    {
        $this->travelTo(now()->setDate(2025, 5, 10)->setTime(12, 0));
        $labelData = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => [], 'warnings' => [], 'expiry_date_text' => $text, 'expiry_date' => $date,
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ])]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')])
            ->assertOk()
            ->assertJsonPath('data.expiry_date_text', $text)
            ->assertJsonPath('data.expiry_date', null)
            ->assertJsonPath('data.expiry_status', 'unknown')
            ->assertJsonPath('data.expiry_alert', null)
            ->assertJsonPath('data.warnings', []);
    }

    #[TestWith(['cURL error 6: Could not resolve host; test-key'])]
    #[TestWith(['cURL error 28: Operation timed out; test-key'])]
    public function test_it_returns_502_without_retrying_connection_failures(string $reason): void
    {
        Log::spy();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::failedConnection($reason)]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')])
            ->assertStatus(502)->assertExactJson([
                'success' => false,
                'message' => 'Gemini service timed out or could not be reached.',
            ]);

        Http::assertSentCount(1);
        Log::shouldHaveReceived('warning')->with('Food label analysis failed.', Mockery::on(
            fn (array $context): bool => $context['status'] === 502
                && $context['reason'] === 'Gemini service timed out or could not be reached.'
                && is_int($context['elapsed_ms'])
                && ! str_contains(json_encode($context), 'test-key'),
        ))->once();
    }

    public function test_it_rejects_missing_or_unsupported_images(): void
    {
        Http::fake();
        $this->postJson('/api/analyze-food-label')->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->create('label.gif', 10, 'image/gif')])
            ->assertUnprocessable()->assertJsonValidationErrors('image');
        $this->postJson('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
            'dietary_preferences' => ['not_a_supported_preference'],
        ])->assertUnprocessable()->assertJsonValidationErrors('dietary_preferences.0');
        Http::assertNothingSent();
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

    #[TestWith(['E 120', 'E120'])]
    #[TestWith(['Colour (120)', 'E120'])]
    #[TestWith(['carmine', 'E120'])]
    #[TestWith(['INS 904', 'E904'])]
    #[TestWith(['E-441', 'E441'])]
    #[TestWith(['E542', 'E542'])]
    public function test_it_flags_animal_derived_additives_for_vegan_and_vegetarian_preferences(string $labelText, string $code): void
    {
        $labelData = [
            'nutrition' => [],
            'ingredients' => [['original_name' => $labelText, 'myanmar_explanation' => null]],
            'additives' => [], 'allergens' => [],
            'health_concerns' => [['preference_key' => 'vegan', 'status' => 'no_conflict_detected', 'evidence' => [], 'message_my' => '']],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ])]);

        $this->postJson('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
            'dietary_preferences' => ['vegan', 'vegetarian'],
        ])->assertOk()
            ->assertJsonPath('data.e_number_details.0.e_number', $code)
            ->assertJsonPath('data.e_number_details.0.recognized', true)
            ->assertJsonPath('data.e_number_details.0.evidence', [$labelText])
            ->assertJsonPath('data.e_number_details.0.dietary_assessments.vegan', 'needs_review')
            ->assertJsonPath('data.e_number_details.0.dietary_assessments.vegetarian', 'needs_review')
            ->assertJsonPath('data.health_concerns.0.status', 'needs_review')
            ->assertJsonPath('data.health_concerns.0.evidence', [$labelText])
            ->assertJsonPath('data.health_concerns.1.preference_key', 'vegetarian')
            ->assertJsonPath('data.health_concerns.1.status', 'needs_review');
    }

    public function test_it_reports_uncertain_sources_and_does_not_downgrade_existing_conflicts(): void
    {
        $labelData = [
            'nutrition' => [], 'ingredients' => [], 'additives' => ['E322', 'E 471'], 'allergens' => [],
            'health_concerns' => [['preference_key' => 'vegan', 'status' => 'needs_review', 'evidence' => ['milk'], 'message_my' => 'နို့ပါဝင်သည်။']],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ])]);

        $this->postJson('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
            'dietary_preferences' => ['vegan', 'halal'],
        ])->assertOk()
            ->assertJsonPath('data.e_number_details.0.name', 'Lecithins')
            ->assertJsonPath('data.e_number_details.0.dietary_assessments.vegan', 'unable_to_assess')
            ->assertJsonPath('data.e_number_details.1.e_number', 'E471')
            ->assertJsonPath('data.e_number_details.1.dietary_assessments.halal', 'unable_to_assess')
            ->assertJsonPath('data.health_concerns.0.status', 'needs_review')
            ->assertJsonPath('data.health_concerns.0.evidence', ['milk', 'E322', 'E 471'])
            ->assertJsonPath('data.health_concerns.1.status', 'unable_to_assess');
    }

    public function test_it_distinguishes_similarly_named_colours_subtypes_and_unknown_codes(): void
    {
        $labelData = [
            'nutrition' => [],
            'ingredients' => [
                ['original_name' => 'Cochineal Red A', 'myanmar_explanation' => null],
                ['original_name' => 'Indigo Carmine', 'myanmar_explanation' => null],
            ],
            'additives' => ['E 160b(ii)', 'E1200', 'E9999'], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ])]);

        $this->postJson('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
            'dietary_preferences' => ['vegan'],
        ])->assertOk()
            ->assertJsonPath('data.e_number_details.0.e_number', 'E124')
            ->assertJsonPath('data.e_number_details.1.e_number', 'E132')
            ->assertJsonPath('data.e_number_details.2.e_number', 'E160B(II)')
            ->assertJsonPath('data.e_number_details.2.recognized', true)
            ->assertJsonPath('data.e_number_details.3.e_number', 'E1200')
            ->assertJsonPath('data.e_number_details.4.e_number', 'E9999')
            ->assertJsonPath('data.e_number_details.4.name', null)
            ->assertJsonPath('data.e_number_details.4.recognized', false)
            ->assertJsonPath('data.health_concerns.0.status', 'unable_to_assess');
    }

    public function test_it_checks_e_numbers_without_dietary_preferences(): void
    {
        $labelData = [
            'nutrition' => [], 'ingredients' => [], 'additives' => ['E120'], 'allergens' => [],
            'health_concerns' => [], 'unreadable_fields' => [], 'warnings' => [],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($labelData)]]]]],
        ])]);

        $this->postJson('/api/analyze-food-label', [
            'image' => UploadedFile::fake()->image('label.jpg'),
        ])->assertOk()
            ->assertJsonPath('data.e_number_details.0.e_number', 'E120')
            ->assertJsonPath('data.e_number_details.0.recognized', true)
            ->assertJsonPath('data.health_concerns', []);
    }

    public function test_it_handles_gemini_errors_and_invalid_json(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => 'quota'], 429)
            ->push(['candidates' => [['content' => ['parts' => [['text' => 'not json']]]]]], 200)]);
        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])->assertStatus(429)->assertJson(['success' => false]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertStatus(502)->assertExactJson(['success' => false, 'message' => 'Gemini returned invalid structured data.']);
        Http::assertSentCount(2);
    }

    public function test_it_returns_502_without_a_fallback_call_when_gemini_is_unavailable(): void
    {
        $data = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        $successResponse = ['candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]]];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::sequence()
            ->push(['error' => ['status' => 'UNAVAILABLE']], 503)
            ->push($successResponse, 200)]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertStatus(502)->assertJsonPath('success', false);
        Http::assertSentCount(1);
    }

    public function test_six_frontend_attempts_make_at_most_six_gemini_calls(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['status' => 'UNAVAILABLE']], 503)]);

        for ($attempt = 0; $attempt < 6; $attempt++) {
            $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
                ->assertStatus(502)->assertJsonPath('success', false);
        }

        Http::assertSentCount(6);
    }

    public function test_it_reports_missing_gemini_configuration(): void
    {
        Http::fake();
        config(['services.gemini.api_key' => null]);
        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.webp')])
            ->assertStatus(503)->assertExactJson(['success' => false, 'message' => 'Gemini API is not configured.']);
        Http::assertNothingSent();
    }

    public function test_it_returns_a_retryable_json_response_when_rate_limited(): void
    {
        $this->freezeTime();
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

        Http::assertSentCount(10);
    }

    #[TestWith([500, 'INTERNAL'])]
    #[TestWith([502, 'BAD_GATEWAY'])]
    #[TestWith([504, 'DEADLINE_EXCEEDED'])]
    #[TestWith([408, 'DEADLINE_EXCEEDED'])]
    #[TestWith([400, 'INVALID_ARGUMENT'])]
    #[TestWith([401, 'UNAUTHENTICATED'])]
    #[TestWith([403, 'PERMISSION_DENIED'])]
    #[TestWith([404, 'NOT_FOUND'])]
    public function test_it_returns_502_and_safe_logs_for_provider_failures(int $status, string $providerStatus): void
    {
        Log::spy();
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['code' => $status, 'status' => $providerStatus, 'message' => 'private label data and test-key'],
        ], $status)]);

        $this->post('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertStatus(502)->assertExactJson([
                'success' => false, 'message' => 'Gemini could not analyze the uploaded image.',
            ]);

        Http::assertSentCount(1);
        Log::shouldHaveReceived('warning')->with('Gemini label analysis request failed.', [
            'status' => $status,
            'model' => 'gemini-3.5-flash-lite',
            'provider_error_status' => $providerStatus,
            'provider_error_code' => $status,
        ])->once();
        Log::shouldHaveReceived('warning')->with('Food label analysis failed.', Mockery::on(
            fn (array $context): bool => $context['status'] === 502
                && $context['reason'] === 'Gemini could not analyze the uploaded image.'
                && is_int($context['elapsed_ms'])
                && ! str_contains(json_encode($context), 'test-key')
                && ! str_contains(json_encode($context), 'private label data'),
        ))->once();
    }

    public function test_it_returns_502_for_a_gemini_project_or_location_precondition_failure(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['status' => 'FAILED_PRECONDITION'],
        ], 400)]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertStatus(502)->assertExactJson([
                'success' => false,
                'message' => 'Gemini rejected this request because the API project or request location is not eligible. Check Gemini API region availability and project setup.',
            ]);

        Http::assertSentCount(1);
    }

    #[TestWith(['Unable to process input image. Please retry.'])]
    #[TestWith(['Provided image is not valid.'])]
    public function test_it_returns_422_without_retrying_images_rejected_by_gemini(string $message): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'error' => ['status' => 'INVALID_ARGUMENT', 'message' => $message],
        ], 400)]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertUnprocessable()->assertExactJson([
                'success' => false, 'message' => 'The uploaded image could not be processed.',
            ]);

        Http::assertSentCount(1);
    }

    #[TestWith(['nutrition', null])]
    #[TestWith(['nutrition', ['120']])]
    #[TestWith(['nutrition.calories', 120])]
    #[TestWith(['product_name', ['Snack']])]
    #[TestWith(['ingredients', ['first' => ['original_name' => 'salt']]])]
    #[TestWith(['ingredients.0.original_name', 123])]
    #[TestWith(['ingredients.0.myanmar_explanation', false])]
    #[TestWith(['warnings', 'uncertain'])]
    #[TestWith(['unreadable_fields.0', 123])]
    #[TestWith(['allergens.0', ['milk']])]
    #[TestWith(['health_concerns.0.status', 'certainly_safe'])]
    #[TestWith(['health_concerns.0.evidence', ['first' => 'salt']])]
    #[TestWith(['health_concerns.0.evidence.0', 123])]
    public function test_it_returns_502_for_malformed_structured_fields(string $field, mixed $value): void
    {
        Log::spy();
        $data = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [],
            'health_concerns' => [['preference_key' => 'vegan', 'status' => 'unable_to_assess', 'evidence' => [], 'message_my' => 'မသေချာပါ။']],
            'unreadable_fields' => [], 'warnings' => [],
        ];
        data_set($data, $field, $value);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]],
        ])]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertStatus(502)->assertExactJson(['success' => false, 'message' => 'Gemini returned invalid structured data.']);

        Http::assertSentCount(1);
        Log::shouldHaveReceived('warning')->with('Food label analysis failed.', Mockery::on(
            fn (array $context): bool => $context['reason'] === 'Gemini returned invalid structured data.',
        ))->once();
    }

    public function test_it_returns_502_when_gemini_returns_no_candidate(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['candidates' => []])]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertStatus(502)->assertJsonPath('success', false);

        Http::assertSentCount(1);
    }

    public function test_an_unreadable_label_preserves_the_non_retryable_frontend_contract(): void
    {
        $data = [
            'nutrition' => [], 'ingredients' => [], 'additives' => [], 'allergens' => [], 'health_concerns' => [],
            'unreadable_fields' => ['ingredients', 'nutrition'], 'warnings' => ['The label is unreadable.'],
        ];
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([
            'candidates' => [['content' => ['parts' => [['text' => json_encode($data)]]]]],
        ])]);

        $response = $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.png')])
            ->assertOk()->assertJsonPath('success', true)
            ->assertJsonPath('data.ingredients', [])
            ->assertJsonPath('data.unreadable_fields', ['ingredients', 'nutrition'])
            ->assertJsonPath('data.warnings', ['The label is unreadable.'])
            ->assertJsonPath('data.product_name', null)
            ->assertJsonPath('data.brand', null)
            ->assertJsonPath('data.serving_size', null)
            ->assertJsonPath('data.servings_per_container', null)
            ->assertJsonPath('data.country_of_origin', null);

        $this->assertCount(11, $response->json('data.nutrition'));
        $this->assertSame([], array_filter($response->json('data.nutrition'), fn (mixed $value): bool => $value !== null));
        Http::assertSentCount(1);
    }

    public function test_it_returns_422_for_an_oversized_image_without_calling_gemini(): void
    {
        Http::fake();

        $this->post('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')->size(10241)])
            ->assertUnprocessable()->assertJsonPath('success', false)->assertJsonValidationErrors('image');

        Http::assertNothingSent();
    }

    public function test_it_returns_422_for_a_corrupt_image_without_calling_gemini(): void
    {
        Http::fake();
        $file = UploadedFile::fake()->createWithContent('label.jpg', 'not an image');
        $upload = new UploadedFile($file->getPathname(), 'label.jpg', 'image/jpeg', null, true);

        $this->post('/api/analyze-food-label', ['image' => $upload])
            ->assertUnprocessable()->assertJsonPath('success', false)->assertJsonValidationErrors('image');

        Http::assertNothingSent();
    }

    public function test_it_returns_413_when_the_request_exceeds_the_php_post_limit(): void
    {
        Http::fake();

        $this->withServerVariables(['CONTENT_LENGTH' => (string) PHP_INT_MAX])
            ->post('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')])
            ->assertStatus(413)->assertHeader('Content-Type', 'application/json');

        Http::assertNothingSent();
    }

    #[TestWith([30, 5, 30])]
    #[TestWith([2, 2, 2])]
    #[TestWith([0, 1, 1])]
    public function test_it_bounds_connection_and_request_timeouts(int $configuredTimeout, int $connectionTimeout, int $requestTimeout): void
    {
        config(['services.gemini.timeout' => $configuredTimeout]);
        $sentOptions = [];
        Http::fake(['generativelanguage.googleapis.com/*' => function (Request $request, array $options) use (&$sentOptions) {
            $sentOptions = $options;

            return Http::response(['error' => ['status' => 'UNAVAILABLE']], 503);
        }]);

        $this->postJson('/api/analyze-food-label', ['image' => UploadedFile::fake()->image('label.jpg')])
            ->assertStatus(502);

        Http::assertSentCount(1);
        $this->assertSame($connectionTimeout, $sentOptions['connect_timeout']);
        $this->assertSame($requestTimeout, $sentOptions['timeout']);
    }

    public function test_it_allows_the_local_vite_origin_through_cors(): void
    {
        $this->call('OPTIONS', '/api/analyze-food-label', [], [], [], [
            'HTTP_ORIGIN' => 'http://localhost:5173',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'POST',
        ])->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
    }
}
