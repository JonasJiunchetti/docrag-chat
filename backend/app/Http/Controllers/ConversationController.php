<?php

namespace App\Http\Controllers;

use App\Http\Requests\StoreConversationRequest;
use App\Http\Resources\ConversationResource;
use App\Http\Resources\ConversationWithMessagesResource;
use App\Models\Conversation;
use App\Services\ChatService;
use App\Services\ConversationHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class ConversationController extends Controller
{
    public function __construct(private readonly ChatService $chat, private readonly ConversationHistory $history) {}

    public function index(Request $request): AnonymousResourceCollection
    {
        return ConversationResource::collection($this->history->list($request->user()));
    }

    public function store(StoreConversationRequest $request): JsonResponse
    {
        $conversation = $this->chat->startConversation($request->user(), $request->question());

        return (new ConversationResource($conversation))->response()->setStatusCode(201);
    }

    public function show(Request $request, Conversation $conversation): ConversationWithMessagesResource
    {
        $this->authorizeOwner($request, 'view', $conversation);

        return new ConversationWithMessagesResource($this->history->open($conversation));
    }

    public function destroy(Request $request, Conversation $conversation): Response
    {
        $this->authorizeOwner($request, 'delete', $conversation);

        $this->history->delete($conversation);

        return response()->noContent();
    }

    /**
     * Someone else's conversation looks the same as one that does not exist, admins included.
     */
    private function authorizeOwner(Request $request, string $ability, Conversation $conversation): void
    {
        abort_unless($request->user()->can($ability, $conversation), 404);
    }
}
