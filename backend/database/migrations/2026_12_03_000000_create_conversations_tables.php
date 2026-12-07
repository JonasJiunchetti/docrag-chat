<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conversations', function (Blueprint $table) {
            $table->id();
            // Users are never hard-deleted, so a conversation always keeps its owner.
            $table->foreignId('user_id')->constrained()->restrictOnDelete();
            $table->string('title');
            $table->timestamp('last_message_at');
            $table->timestamps();

            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20);
            $table->text('content');
            $table->boolean('not_found')->default(false);
            $table->timestamps();

            $table->index(['conversation_id', 'id']);
        });

        Schema::create('message_citations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('message_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            // A snapshot: the citation outlives its document (specs/architecture.md "Chat and conversations").
            $table->foreignId('document_id')->nullable()->constrained()->nullOnDelete();
            $table->string('document_name');
            $table->unsignedInteger('page')->nullable();
            $table->text('content');
            $table->timestamps();

            $table->unique(['message_id', 'number']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('message_citations');
        Schema::dropIfExists('messages');
        Schema::dropIfExists('conversations');
    }
};
