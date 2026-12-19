<?php

namespace App\Http\Controllers;

use App\Http\Requests\AnalyzeFoodLabelRequest;
use App\Services\GeminiVisionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FoodLabelController extends Controller
{
    public function __construct(private readonly GeminiVisionService $geminiVisionService) {}

    public function analyze(AnalyzeFoodLabelRequest $request): JsonResponse
    {
        $startedAt = hrtime(true);

        try {
            return response()->json([
                'success' => true,
                'data' => $this->geminiVisionService->analyze(
                    $request->file('image'),
                    $request->validated('dietary_preferences', []),
                    $request->validated('allergens_to_avoid', []),
                ),
            ]);
        } catch (RuntimeException $exception) {
            $statuses = [
                'Gemini API is not configured.' => 503,
                'Gemini rate limit or quota exceeded.' => 429,
                'Gemini returned invalid structured data.' => 502,
                'Gemini service timed out or could not be reached.' => 502,
                'Gemini rejected this request because the API project or request location is not eligible. Check Gemini API region availability and project setup.' => 502,
                'The uploaded image type is not supported.' => 422,
                'The uploaded image could not be processed.' => 422,
            ];
            $message = array_key_exists($exception->getMessage(), $statuses)
                ? $exception->getMessage()
                : 'Gemini could not analyze the uploaded image.';
            $status = $statuses[$message] ?? 502;

            Log::warning('Food label analysis failed.', [
                'status' => $status,
                'reason' => $message,
                'model' => config('services.gemini.model'),
                'elapsed_ms' => (int) ((hrtime(true) - $startedAt) / 1_000_000),
                'exception' => ($exception->getPrevious() ?? $exception)::class,
            ]);

            return response()->json(['success' => false, 'message' => $message], $status);
        }
    }
}
