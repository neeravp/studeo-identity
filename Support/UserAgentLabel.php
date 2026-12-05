<?php

declare(strict_types=1);

namespace Studeo\Identity\Support;

/**
 * The readable name of a device for a list of sessions ("Chrome on macOS"), made from the user agent string that the browser sent. The names of browsers
 * and systems are proper nouns and stay as they are; the words around them and the text for a device that is not recognised go through the translator,
 * so a host translates them in its own language file.
 */
final class UserAgentLabel
{
    /** The browsers, in the order they are tried: a browser that is built on another carries the name of the other too, so it comes first. */
    private const array BROWSERS = [
        'Edge' => '/\b(Edg|EdgA|EdgiOS)\//',
        'Opera' => '/\b(OPR|OPiOS)\/|\bOpera\b/',
        'Samsung Internet' => '/\bSamsungBrowser\//',
        'Firefox' => '/\b(Firefox|FxiOS)\//',
        'Chrome' => '/\b(Chrome|CriOS|Chromium)\//',
        'Safari' => '/\bVersion\/[\d.]+.*\bSafari\//',
    ];

    /** The systems, in the order they are tried: an iPad and an iPhone say "like Mac OS X", an Android phone says "Linux", a Chromebook says "Linux". */
    private const array PLATFORMS = [
        'iPhone' => '/\biPhone\b/',
        'iPad' => '/\biPad\b/',
        'Android' => '/\bAndroid\b/',
        'ChromeOS' => '/\bCrOS\b/',
        'Windows' => '/\bWindows\b/',
        'macOS' => '/\bMacintosh\b|\bMac OS X\b/',
        'Linux' => '/\bLinux\b|\bX11\b/',
    ];

    public static function of(?string $userAgent): string
    {
        $agent = (string) $userAgent;
        $browser = self::first(self::BROWSERS, $agent);
        $platform = self::first(self::PLATFORMS, $agent);

        if ($browser !== null && $platform !== null) {
            return __(':browser on :platform', ['browser' => $browser, 'platform' => $platform]);
        }

        return $browser ?? $platform ?? __('Unknown device');
    }

    /**
     * @param  array<string, string>  $patterns
     */
    private static function first(array $patterns, string $agent): ?string
    {
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $agent) === 1) {
                return $name;
            }
        }

        return null;
    }
}
