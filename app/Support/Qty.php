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

    /**
     * Ids of the Regular products among these. Their packs are sent with no name, so screens show a plain number
     * ("20"), and only products with variations show variation names ("20 Bigs").
     *
     * @param  array<int, int>  $productIds
     * @return array<int, true>
     */
    public static function regularIds(array $productIds): array
    {
        return Product::withoutGlobalScopes()->whereIn('id', $productIds)->get(['id', 'kind', 'is_bundle', 'sells_group', 'sells_variations'])
            ->filter(fn ($p) => $p->kind === 'regular')->mapWithKeys(fn ($p) => [$p->id => true])->all();
    }

    /** A pack as sent to screens: nameless for a Regular product. */
    public static function pack(array $pack, bool $regular): array
    {
        return $regular ? ['name' => ''] + $pack : $pack;
    }

    /**
     * @param  bool  $whole  Whole variations only: a loose leftover smaller than any variation is left out ("7 Crates",
     *                       never "7.75 Crates"). For reports, where the exact count of loose bottles doesn't matter.
     */
    public static function text(Product $product, int $qty, bool $whole = true): string
    {
        $product->loadMissing('units.unit');
        $base = $product->units->firstWhere('is_base', true)?->unit?->name;
        $base = self::isPiece($base) ? null : $base;
        if ($product->kind === 'regular') {
            // Shown as a plain number of the product: in its pack when it is counted in pieces.
            $pack = $product->units->where('is_base', false)->where('is_group', false)->where('is_active', true)->sortByDesc('factor')->first();
            $n = $pack && ! $base ? $qty / $pack->factor : $qty;
            if ($whole) {
                $n = $n < 0 ? -floor(-$n) : floor($n);
            }

            return is_int($n) || floor($n) == $n ? number_format((int) $n) : rtrim(rtrim(number_format($n, 2), '0'), '.');
        }
        return self::variations($product, $qty, $whole);
    }

    /**
     * The same goods written out in whole variations, largest first: "191 FULL CRATE + 1 HALF CRATE + 1 SIXBOTTLES".
     *
     * Reports need this even for a Regular product, where text() gives a plain count in the biggest variation. A
     * plain count cannot be multiplied back out to the money: the odd half crate and six-pack are missing from it,
     * and a depot checking its own figures finds them short.
     */
    public static function variations(Product $product, int $qty, bool $whole = true): string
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
            if ($i === $packs->count() - 1 && ! $base && ! $whole && $left % $u->factor !== 0) {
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

    /** In whole variations where that is exact ("10 Crates"); otherwise to two decimals, so nothing is hidden. */
    public static function exact(Product $product, int $qty): string
    {
        $whole = self::text($product, $qty, true);
        $part = self::text($product, $qty, false);

        return $whole === $part ? $whole : $part;
    }

    private static function count(int|float $n, string $name): string
    {
        $num = is_float($n) ? rtrim(rtrim(number_format($n, 2), '0'), '.') : number_format($n);

        // A name typed in capitals gets a capital S: "2 FULL CRATES", never "2 FULL CRATEs".
        $s = $name === mb_strtoupper($name) && preg_match('/[A-Z]/', $name) ? 'S' : 's';

        return trim($num.' '.($n == 1 || preg_match('/s$/i', $name) ? $name : $name.$s));
    }
}
