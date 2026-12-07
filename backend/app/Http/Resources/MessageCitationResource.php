<?php

namespace App\Http\Resources;

use App\Models\MessageCitation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * @mixin MessageCitation
 */
class MessageCitationResource extends JsonResource
{
    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        return [
            'number' => $this->number,
            'document_id' => $this->document_id,
            'document_name' => $this->document_name,
            'page' => $this->page,
            'content' => $this->content,
        ];
    }
}
