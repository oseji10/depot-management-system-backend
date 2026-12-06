<?php

namespace App\Modules\Catalogue\Support;

use App\Modules\Catalogue\Models\PackagingType;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The business's packaging types, with the four usual ones created the first time they are needed. */
class PackagingTypes
{
    public const DEFAULTS = [
        ['code' => 'rgb', 'name' => 'RGB', 'is_returnable' => true, 'usual_unit' => 'Bottle', 'sort_order' => 1],
        ['code' => 'pet', 'name' => 'PET', 'is_returnable' => false, 'usual_unit' => 'Plastic bottle', 'sort_order' => 2],
        ['code' => 'can', 'name' => 'CAN', 'is_returnable' => false, 'usual_unit' => 'Can', 'sort_order' => 3],
        ['code' => 'other', 'name' => 'Other', 'is_returnable' => false, 'usual_unit' => null, 'sort_order' => 9],
    ];

    public static function ensure(int $storeId): void
    {
        if (DB::table('packaging_types')->where('store_id', $storeId)->exists()) {
            return;
        }

        foreach (self::DEFAULTS as $d) {
            DB::table('packaging_types')->insertOrIgnore([...$d, 'store_id' => $storeId, 'is_active' => true, 'created_at' => now(), 'updated_at' => now()]);
        }
    }

    /** A short code for a new type, unique in the business: "Glass jar" → "glass-jar". */
    public static function codeFor(int $storeId, string $name): string
    {
        $base = Str::limit(Str::slug($name), 24, '') ?: 'type';
        $code = $base;
        for ($i = 2; DB::table('packaging_types')->where('store_id', $storeId)->where('code', $code)->exists(); $i++) {
            $code = Str::limit($base, 20, '').'-'.$i;
        }

        return $code;
    }

    /** Finds a type from what someone typed in a spreadsheet: its code or its name, or the first word of its name ("RGB"). */
    public static function match(int $storeId, ?string $typed): ?PackagingType
    {
        $t = mb_strtolower(trim((string) $typed));
        if ($t === '') {
            return null;
        }
        self::ensure($storeId);
        $aliases = ['glass' => 'rgb', 'glass bottle' => 'rgb', 'returnable glass bottle' => 'rgb', 'plastic' => 'pet', 'plastic bottle' => 'pet', 'cans' => 'can', 'canned' => 'can'];
        $t = $aliases[$t] ?? $t;

        $types = PackagingType::withoutGlobalScopes()->where('store_id', $storeId)->get();

        return $types->first(fn ($p) => mb_strtolower($p->code) === $t)
            ?? $types->first(fn ($p) => mb_strtolower($p->name) === $t)
            ?? $types->first(fn ($p) => mb_strtolower(strtok($p->name, ' (')) === $t);
    }
}
