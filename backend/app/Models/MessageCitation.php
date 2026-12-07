<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A snapshot of the passage an answer cites. document_id becomes null when the document is deleted;
 * the name, page and passage text stay.
 *
 * @property int $id
 * @property int $message_id
 * @property int $number
 * @property int|null $document_id
 * @property string $document_name
 * @property int|null $page
 * @property string $content
 */
class MessageCitation extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'number' => 'integer',
            'document_id' => 'integer',
            'page' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Message, $this>
     */
    public function message(): BelongsTo
    {
        return $this->belongsTo(Message::class);
    }
}
