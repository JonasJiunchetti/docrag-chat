<?php

namespace App\Models;

use App\Enums\DocumentFormat;
use App\Enums\DocumentStatus;
use Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $original_name
 * @property DocumentFormat $format
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $content_hash
 * @property string $storage_path
 * @property DocumentStatus $status
 * @property string|null $failure_reason
 * @property int $uploaded_by
 * @property Carbon|null $processed_at
 * @property Carbon $created_at
 * @property-read User $uploader
 */
class Document extends Model
{
    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    /**
     * New documents start as processing; F004 moves them to ready or failed.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'status' => 'processing',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'format' => DocumentFormat::class,
            'status' => DocumentStatus::class,
            'size_bytes' => 'integer',
            'processed_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return HasMany<DocumentChunk, $this>
     */
    public function chunks(): HasMany
    {
        return $this->hasMany(DocumentChunk::class);
    }
}
