<?php

namespace App\Support;

use App\Modules\Catalogue\Models\Product;

/**
 * Stock is counted in pieces behind the scenes, but nobody using the system sees pieces: quantities are written in
 * the variations a product is sold in ("20 Bigs", "3 Larges + 1 Small"), or as a plain number.
 */
class Qty
{
    public const PIECE = '/^(pcs?|pcss|pces?|pieces?|pc\.?|units?|each|ea|items?|singles?)$/i';

    public static function isPiece(?string $name): bool
    {
        return $name === null || trim($name) === '' || (bool) preg_match(self::PIECE, trim($name));
    }

    public static function text(Product $product, int $qty): string
    {
        $product->loadMissing('units.unit');
        $base = $product->units->firstWhere('is_base', true)?->unit?->name;
        $base = self::isPiece($base) ? null : $base;
        $packs = $product->units->where('is_base', false)->where('is_group', false)->where('factor', '>', 1);
        $live = $packs->where('is_active', true);
        $packs = ($live->isNotEmpty() ? $live : $packs->sortByDesc('factor')->take(1))->sortByDesc('factor')->values();

        $left = abs($qty);
        $parts = [];
        foreach ($packs as $i => $u) {
            $n = intdiv($left, (int) $u->factor);
            if ($i === $packs->count() - 1 && ! $base && $left % $u->factor !== 0) {
                $n = round($left / $u->factor, 2);
            }
            if ($n > 0) {
                $parts[] = self::count($n, $u->unit?->name ?? '');
                $left -= min($left, (int) round($n * $u->factor));
            }
        }
        if ($base && $left > 0) {
            $parts[] = self::count($left, $base);
        }
        if ($parts === []) {
            $parts[] = $packs->isNotEmpty() ? self::count(0, $packs->first()->unit?->name ?? '') : ($base ? self::count(0, $base) : '0');
        }
        if ($packs->isEmpty() && ! $base) {
            $parts = [number_format($left)];
        }

        return ($qty < 0 ? '-' : '').implode(' + ', $parts);
    }

    private static function count(int|float $n, string $name): string
    {
        $num = is_float($n) ? rtrim(rtrim(number_format($n, 2), '0'), '.') : number_format($n);

        return trim($num.' '.($n == 1 || preg_match('/s$/i', $name) ? $name : $name.'s'));
    }
}
