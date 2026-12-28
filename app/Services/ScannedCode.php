<?php

namespace App\Services;

/**
 * A barcode scanner types like a keyboard, so with the Arabic layout on «S1-12» arrives as Arabic letters.
 * Turns such text back into the English characters on the same keys.
 */
class ScannedCode
{
    /**
     * Arabic (101) layout characters and the English key they sit on; Arabic-Indic digits become Western ones.
     *
     * @var array<string, string>
     */
    private const KEYS = [
        // Shifted keys first: their combined lam-alef forms are longer and must win over single letters.
        'لإ' => 'T', 'لأ' => 'G', 'لآ' => 'B', 'لا' => 'B',
        'ض' => 'Q', 'ص' => 'W', 'ث' => 'E', 'ق' => 'R', 'ف' => 'T', 'غ' => 'Y', 'ع' => 'U', 'ه' => 'I',
        'خ' => 'O', 'ح' => 'P', 'ج' => '[', 'د' => ']', 'ش' => 'A', 'س' => 'S', 'ي' => 'D', 'ب' => 'F',
        'ل' => 'G', 'ا' => 'H', 'ت' => 'J', 'ن' => 'K', 'م' => 'L', 'ك' => ';', 'ط' => "'", 'ئ' => 'Z',
        'ء' => 'X', 'ؤ' => 'C', 'ر' => 'V', 'ى' => 'N', 'ة' => 'M', 'و' => ',', 'ز' => '.', 'ظ' => '/',
        'ذ' => '`',
        'َ' => 'Q', 'ً' => 'W', 'ُ' => 'E', 'ٌ' => 'R', 'إ' => 'Y', '‘' => 'U', '÷' => 'I', '×' => 'O',
        '؛' => 'P', 'ِ' => 'A', 'ٍ' => 'S', 'أ' => 'H', 'ـ' => 'J', '،' => 'K', 'ْ' => 'X', 'آ' => 'N',
        '’' => 'M', '؟' => '?',
        '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7',
        '٨' => '8', '٩' => '9', '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5',
        '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
    ];

    /**
     * The code as typed on an English keyboard, or the same text when it holds no Arabic layout characters.
     */
    public static function toEnglishLayout(string $code): string
    {
        if (preg_match('/[^\x00-\x7F]/', $code) !== 1) {
            return $code;
        }

        return strtr($code, self::KEYS);
    }

    /**
     * An invoice number typed on the Arabic layout, such as «ش1-12» for «A1-12», as its English keys. Text that does
     * not read as a number of letters, digits and hyphens, such as a customer's name, is returned unchanged.
     */
    public static function documentNumber(string $search): string
    {
        $number = self::toEnglishLayout($search);

        return preg_match('/^(?=.*\d)[A-Z0-9-]+$/i', $number) === 1 ? $number : $search;
    }
}
