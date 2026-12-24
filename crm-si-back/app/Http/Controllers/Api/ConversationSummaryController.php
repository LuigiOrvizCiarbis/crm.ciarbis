<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\TranslationException;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Services\Ai\ConversationSummaryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConversationSummaryController extends Controller
{
    public function __construct(private ConversationSummaryService $summaries) {}

    public function store(Request $request, Conversation $conversation): JsonResponse
    {
        $this->authorize('view', $conversation);

        try {
            $data = $this->summaries->summarize($conversation, $request->boolean('refresh'));
        } catch (TranslationException $e) {
            return response()->json(['message' => $e->getMessage(), 'error_code' => $e->errorCode], $e->status);
        }

        return response()->json(['data' => $data]);
    }
}
