<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::ensureVectorExtensionExists();
    }

    public function down(): void
    {
        // The extension is shared database infrastructure; dropping it would also drop vector columns.
    }
};
