<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Let through the credit sales left waiting on a step that no longer exists.
 *
 * Credit sales were held at "awaiting approval" until someone decided on them, and nobody was watching the queue:
 * the goods had already gone out, so the sales sat there flagged while the depot carried on. The step is gone, and
 * these are released with it. Any that were actually turned down are left as they are — that was a real decision.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('sales')->where('approval_status', 'pending')->update([
            'approval_status' => 'approved',
            'approval_note' => DB::raw("COALESCE(approval_note, 'Released when the approval step was removed')"),
        ]);
    }

    public function down(): void
    {
        // These were never really waiting on anybody; putting them back would only flag them again.
    }
};
