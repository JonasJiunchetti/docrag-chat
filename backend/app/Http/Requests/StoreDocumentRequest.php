<?php

namespace App\Http\Requests;

use App\DataTransferObjects\IncomingDocument;
use App\Enums\DocumentFormat;
use App\Models\Document;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class StoreDocumentRequest extends FormRequest
{
    /** Upload limit in kilobytes (docs/foundations.md Part B "File storage": 20 MB). */
    public const MAX_KILOBYTES = 20 * 1024;

    public function authorize(): bool
    {
        return $this->user()->can('create', Document::class);
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        $extensions = implode(',', array_column(DocumentFormat::cases(), 'value'));

        return [
            'file' => [
                'bail',
                'required',
                'file',
                'max:'.self::MAX_KILOBYTES,
                'extensions:'.$extensions,
                function (string $attribute, mixed $value, Closure $fail): void {
                    if (! $value instanceof UploadedFile) {
                        return;
                    }
                    $format = DocumentFormat::fromExtension($value->getClientOriginalExtension());
                    if ($format === null || ! $format->accepts($value->getMimeType())) {
                        $fail('The file content does not match its extension.');
                    }
                },
            ],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'file.max' => 'The file must not be larger than 20 MB.',
            'file.extensions' => 'Only PDF, DOCX, TXT and Markdown (.md) files are accepted.',
        ];
    }

    public function incomingDocument(): IncomingDocument
    {
        /** @var UploadedFile $file */
        $file = $this->file('file');

        return new IncomingDocument(path: (string) $file->getRealPath(), originalName: $file->getClientOriginalName(), extension: $file->getClientOriginalExtension(), mimeType: (string) $file->getMimeType(), size: (int) $file->getSize());
    }
}
