<?php

namespace Database\Factories;

use App\Enums\DocumentFormat;
use App\Enums\DocumentStatus;
use App\Models\Document;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<Document>
 */
class DocumentFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'original_name' => fake()->words(3, true).'.txt',
            'format' => DocumentFormat::Txt,
            'mime_type' => 'text/plain',
            'size_bytes' => fake()->numberBetween(100, 100_000),
            'content_hash' => hash('sha256', Str::random(40)),
            'storage_path' => 'documents/'.Str::random(40).'.txt',
            'status' => DocumentStatus::Processing,
            'uploaded_by' => User::factory()->admin(),
        ];
    }

    public function ready(): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => DocumentStatus::Ready,
            'processed_at' => now(),
        ]);
    }

    public function failed(string $reason = 'No text could be read from this file.'): static
    {
        return $this->state(fn (array $attributes) => [
            'status' => DocumentStatus::Failed,
            'failure_reason' => $reason,
            'processed_at' => now(),
        ]);
    }
}
