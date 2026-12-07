<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Services\ChatService;
use Illuminate\Http\JsonResponse;

class ConversationController extends Controller
{
    public function __construct(private readonly ChatService $chat) {}

    public function store(StoreConversationRequest $request): JsonResponse
    {
        $conversation = $this->chat->startConversation($request->user(), $request->question());

        return (new ConversationResource($conversation))->response()->setStatusCode(201);
    }
}
