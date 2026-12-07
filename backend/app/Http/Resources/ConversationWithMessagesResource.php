<?php

namespace App\Http\Resources;

use App\Models\Conversation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * A conversation with its messages in order. A citation whose document was deleted has a null document_id.
 *
 * @mixin Conversation
 */
class ConversationWithMessagesResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            ...(new ConversationResource($this->resource))->toArray($request),
            'messages' => MessageResource::collection($this->whenLoaded('messages')),
        ];
    }
}
