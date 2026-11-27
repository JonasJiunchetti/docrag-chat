<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('documents', function (Blueprint $table) {
            $table->id();
            $table->string('original_name');
            $table->string('format', 10);
            $table->string('mime_type');
            $table->unsignedBigInteger('size_bytes');
            // Final guard against duplicate content, including two concurrent uploads.
            $table->char('content_hash', 64)->unique();
            $table->string('storage_path');
            $table->string('status')->default('processing');
            $table->text('failure_reason')->nullable();
            // Users are never hard-deleted, so a document always keeps its uploader.
            $table->foreignId('uploaded_by')->constrained('users')->restrictOnDelete();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('documents');
    }
};
