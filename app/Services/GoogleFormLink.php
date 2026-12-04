<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * Google Forms links as teachers paste them, and the version that can be shown inside ChemTrack.
 */
class GoogleFormLink
{
    private const FORM_PATH = '~^/forms(?:/u/\d+)?/d/(e/)?([A-Za-z0-9_-]+)~';

    /**
     * The responder view with `embedded=true`, or null when the link is not a full Google Forms link.
     */
    public static function embedUrl(?string $url): ?string
    {
        $parts = parse_url(trim((string) $url));
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || strtolower($parts['host'] ?? '') !== 'docs.google.com'
            || ! preg_match(self::FORM_PATH, $parts['path'] ?? '', $match)) {
            return null;
        }
        // Keep pre-filled answers (`entry.123=…`) and drop sharing and editor parameters. The query is
        // split by hand because parse_str() would turn the dot in `entry.123` into an underscore.
        $prefilled = array_filter(explode('&', $parts['query'] ?? ''), fn (string $pair): bool => (bool) preg_match('/^entry\.\d+=/', $pair));

        return 'https://docs.google.com/forms/d/'.$match[1].$match[2].'/viewform?'.implode('&', ['embedded=true', ...$prefilled]);
    }

    /**
     * Follows a forms.gle short link once, so the full link can be shown inside ChemTrack.
     * Any other link, or a short link that cannot be followed, is returned unchanged.
     */
    public static function resolve(?string $url): ?string
    {
        if (! is_string($url) || ! preg_match('~^https://forms\.gle/[A-Za-z0-9_-]+/?$~', $url)) {
            return $url;
        }
        try {
            $location = Http::withoutRedirecting()->timeout(5)->get($url)->header('Location');
        } catch (Throwable) {
            return $url;
        }

        return self::embedUrl($location) !== null && strlen($location) <= 2048 ? $location : $url;
    }
}
