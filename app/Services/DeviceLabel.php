<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * A short readable name for the device a request came from, such as «iPhone · iOS 18.2 · Safari»
 * or «Android 14 · SM-S928B · Chrome». Browsers never reveal the exact iPhone model, so an iPhone
 * is named by its iOS version only; Android phones give their model through the UA or Client Hints.
 */
class DeviceLabel
{
    public static function fromRequest(?Request $request = null): ?string
    {
        $request ??= request();
        $userAgent = trim((string) $request->userAgent());

        if ($userAgent === '' || $userAgent === 'Symfony') {
            return null;
        }

        $hintedModel = trim((string) $request->header('Sec-CH-UA-Model'), ' "');

        return self::fromUserAgent($userAgent, $hintedModel !== '' ? $hintedModel : null);
    }

    public static function fromUserAgent(string $userAgent, ?string $hintedModel = null): ?string
    {
        if (str_starts_with($userAgent, 'Dart/')) {
            return 'تطبيق POS';
        }

        $parts = array_values(array_filter([self::device($userAgent, $hintedModel), self::browser($userAgent)]));

        return $parts === [] ? null : Str::limit(implode(' · ', $parts), 117);
    }

    private static function device(string $userAgent, ?string $hintedModel): ?string
    {
        if (preg_match('/iPhone OS (\d+)(?:_(\d+))?/', $userAgent, $matches)) {
            return 'iPhone · iOS '.self::version($matches);
        }

        if (preg_match('/iPad.*OS (\d+)(?:_(\d+))?/', $userAgent, $matches)) {
            return 'iPad · iPadOS '.self::version($matches);
        }

        if (preg_match('/Android ([\d.]+)(?:;\s*([^;)]+))?/', $userAgent, $matches)) {
            $model = $hintedModel ?? trim(Str::before($matches[2] ?? '', ' Build/'));
            $model = in_array($model, ['', 'K', 'wv'], true) ? null : $model;

            return implode(' · ', array_filter(['Android '.$matches[1], $model]));
        }

        return match (true) {
            str_contains($userAgent, 'Electron') => 'تطبيق سطح المكتب',
            str_contains($userAgent, 'Windows') => 'Windows',
            str_contains($userAgent, 'Macintosh') => 'Mac',
            str_contains($userAgent, 'CrOS') => 'ChromeOS',
            str_contains($userAgent, 'Linux') => 'Linux',
            default => null,
        };
    }

    private static function browser(string $userAgent): ?string
    {
        return match (true) {
            str_contains($userAgent, 'Electron') => null,
            str_contains($userAgent, 'Edg') => 'Edge',
            str_contains($userAgent, 'OPR/') || str_contains($userAgent, 'Opera') => 'Opera',
            str_contains($userAgent, 'SamsungBrowser') => 'Samsung Internet',
            str_contains($userAgent, 'FxiOS') || str_contains($userAgent, 'Firefox') => 'Firefox',
            str_contains($userAgent, 'CriOS') || str_contains($userAgent, 'Chrome') => 'Chrome',
            str_contains($userAgent, 'Safari') => 'Safari',
            default => null,
        };
    }

    /**
     * @param  array<int, string>  $matches
     */
    private static function version(array $matches): string
    {
        return $matches[1].(isset($matches[2]) && $matches[2] !== '' ? '.'.$matches[2] : '');
    }
}
