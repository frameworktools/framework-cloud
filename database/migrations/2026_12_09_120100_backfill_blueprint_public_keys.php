<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

return new class extends Migration
{
    public function up(): void
    {
        // Blueprints without a link key get one; existing keys are already shared, so they stay
        DB::table('blueprints')->whereNull('public_key')->orderBy('id')->select('id')->chunkById(500, function ($rows) {
            foreach ($rows as $row) {
                DB::table('blueprints')->where('id', $row->id)->whereNull('public_key')->update(['public_key' => Str::random(16)]);
            }
        });
    }

    public function down(): void
    {
        // Keys may already be shared, so they stay
    }
};
