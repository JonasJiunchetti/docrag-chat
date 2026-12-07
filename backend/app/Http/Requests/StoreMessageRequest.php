<?php

namespace App\Http\Requests;

use App\Models\Conversation;
use Illuminate\Foundation\Http\FormRequest;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class StoreMessageRequest extends FormRequest
{
    public function authorize(): bool
    {
        /** @var Conversation $conversation */
        $conversation = $this->route('conversation');

        return $this->user()->can('addMessage', $conversation);
    }

    /**
     * Someone else's conversation looks the same as one that does not exist.
     */
    protected function failedAuthorization(): void
    {
        throw new NotFoundHttpException;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function rules(): array
    {
        return [
            'question' => ['required', 'string', 'max:'.StoreConversationRequest::MAX_QUESTION_CHARS],
        ];
    }

    public function question(): string
    {
        return trim((string) $this->validated('question'));
    }
}
