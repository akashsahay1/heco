<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * A guide who speaks a language other than English, as a guide preference
 * (HECO's feedback, 2026-12-23).
 */
return new class extends Migration
{
    private const NAME = 'Other language speaking guide';

    public function up(): void
    {
        $list = DB::table('system_lists')->where('list_type', 'guide_preference');
        if ((clone $list)->where('name', self::NAME)->exists()) {
            return;
        }

        DB::table('system_lists')->insert([
            'list_type' => 'guide_preference',
            'name' => self::NAME,
            'description' => 'Guide fluent in a language other than English, such as French or German. Write the language in Other Preferences.',
            'is_active' => true,
            'sort_order' => (int) (clone $list)->max('sort_order') + 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function down(): void
    {
        DB::table('system_lists')->where('list_type', 'guide_preference')->where('name', self::NAME)->delete();
    }
};
