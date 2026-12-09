<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /** Tables whose rows get a link key, as blueprints have. */
    private const TABLES = ['skills', 'facets'];

    public function up(): void
    {
        // The address of a public or unlisted skill's or piece's page,
        // /s/{public_key} or /p/{public_key}. Random, so an unlisted one
        // can't be found by counting ids.
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->string('public_key', 24)->nullable()->unique();
            });

            // Every existing row gets its key now, so its link works at once
            DB::table($table)->whereNull('public_key')->orderBy('id')->select('id')->chunkById(500, function ($rows) use ($table) {
                foreach ($rows as $row) {
                    DB::table($table)->where('id', $row->id)->update(['public_key' => Str::random(16)]);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            Schema::table($table, function (Blueprint $t) {
                $t->dropUnique(['public_key']);
                $t->dropColumn('public_key');
            });
        }
    }
};
