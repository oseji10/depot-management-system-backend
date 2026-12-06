<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** The usual packaging types read RGB, PET and CAN. Names a business has changed itself are left alone. */
return new class extends Migration
{
    public function up(): void
    {
        foreach (['rgb' => ['RGB (returnable glass)', 'RGB'], 'pet' => ['PET (plastic)', 'PET'], 'can' => ['Can', 'CAN']] as $code => [$old, $new]) {
            DB::table('packaging_types')->where('code', $code)->where('name', $old)->update(['name' => $new, 'updated_at' => now()]);
        }
    }

    public function down(): void
    {
    }
};
