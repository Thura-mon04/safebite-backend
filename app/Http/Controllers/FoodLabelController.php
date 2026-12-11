<?php

namespace App\Http\Controllers;

use App\Http\Requests\AnalyzeFoodLabelRequest;
use App\Services\GeminiVisionService;
use Illuminate\Http\JsonResponse;
use RuntimeException;

class FoodLabelController extends Controller
{
    public function __construct(private readonly GeminiVisionService $geminiVisionService) {}

    public function analyze(AnalyzeFoodLabelRequest $request): JsonResponse
    {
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
            $message = $exception->getMessage();
            $status = match ($message) {
                'Gemini API is not configured.' => 503,
                'Gemini rate limit or quota exceeded.' => 429,
                'Gemini returned invalid structured data.' => 502,
                default => 502,
            };

            return response()->json(['success' => false, 'message' => $message], $status);
        }
    }
}
