<?php

namespace App\Services;

/**
 * Reads a number typed by hand: Arabic or Persian digits, and a comma or the Arabic decimal mark
 * as the decimal point («5,5» and «٥٫٥» are both 5.5). Returns null when it is not a number.
 */
class DecimalInput
{
    public static function parse(mixed $value): ?float
    {
        $text = strtr(trim((string) $value), [
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٫' => '.', ',' => '.', '،' => '.', ' ' => '',
        ]);

        if ($text === '') {
            return 0.0;
        }

        return is_numeric($text) ? (float) $text : null;
    }
}
