<?php

namespace App\Support;

class Phone
{
    /**
     * The same number, written the one way, so a customer cannot be added twice under 08030001111, +2348030001111
     * and 0803 000 1111. Only used for matching: the number is still stored and shown exactly as it was typed.
     *
     * Nigerian numbers come out as the familiar 11 digits starting with 0. Anything else keeps its digits, so a
     * foreign number is still compared against itself.
     */
    public static function key(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone) ?? '';

        if ($digits === '') {
            return null;
        }

        // +234 803 000 1111 and 234 803 000 1111 are both 0803 000 1111.
        if (str_starts_with($digits, '234') && strlen($digits) === 13) {
            return '0'.substr($digits, 3);
        }

        // 8030001111, typed without the leading zero.
        if (strlen($digits) === 10 && ! str_starts_with($digits, '0')) {
            return '0'.$digits;
        }

        return $digits;
    }
}
