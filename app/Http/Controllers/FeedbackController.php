<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreFeedbackRequest;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class FeedbackController extends Controller
{
    public function store(StoreFeedbackRequest $request): JsonResponse
    {
        $chatId = (string) config('services.telegram.feedback_chat_id');
        $botToken = (string) config('services.telegram.feedback_bot_token');

        if ($chatId === '' || $botToken === '') {
            return response()->json(['success' => false, 'message' => 'Feedback delivery is not configured.'], 503);
        }

        $data = $request->validated();
        $lines = ['New SafeBite feedback'];

        if (($data['name'] ?? null) !== null) {
            $lines[] = 'Name: '.$data['name'];
        }

        if (($data['email'] ?? null) !== null) {
            $lines[] = 'Email: '.$data['email'];
        }

        $lines[] = "Message:\n".$data['message'];

        try {
            $response = Http::connectTimeout(3)->timeout(10)->post('https://api.telegram.org/bot'.$botToken.'/sendMessage', [
                'chat_id' => $chatId,
                'text' => implode("\n\n", $lines),
            ]);
        } catch (ConnectionException $exception) {
            Log::warning('Feedback delivery to Telegram failed.', ['exception' => $exception::class]);

            return response()->json(['success' => false, 'message' => 'Feedback could not be sent. Please try again later.'], 502);
        }

        if ($response->failed() || $response->json('ok') !== true) {
            Log::warning('Feedback delivery to Telegram failed.', ['status' => $response->status()]);

            return response()->json(['success' => false, 'message' => 'Feedback could not be sent. Please try again later.'], 502);
        }

        return response()->json(['success' => true, 'message' => 'Thank you for your feedback.']);
    }
}
