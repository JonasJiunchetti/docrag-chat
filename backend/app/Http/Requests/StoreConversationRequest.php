<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreConversationRequest extends FormRequest
{
    public const MAX_QUESTION_CHARS = 2000;

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.self::MAX_QUESTION_CHARS],
        ];
    }

    public function question(): string
    {
        return trim((string) $this->validated('question'));
    }
}
