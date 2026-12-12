<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->unsignedInteger('flattened_through')->nullable();
        });

        // After flattening, only v1 remained. Include trashed rows when
        // inferring the first subsequent publish. Purged rows leave no history.
        DB::table('documents')->whereNotNull('flattened_at')->update([
            'flattened_through' => DB::raw('coalesce((select min(number) from document_versions
                where document_id = documents.id and number > 1), next_version_number) - 1'),
        ]);
    }

    public function down(): void
    {
        Schema::table('documents', function (Blueprint $table) {
            $table->dropColumn('flattened_through');
        });
    }
};
