<?php

namespace App\Services;

/**
 * Turns a teacher's video link into a player that can be shown inside ChemTrack.
 *
 * Only YouTube, Vimeo and Google Drive are recognised. Any other link returns null and students
 * open it in a new tab instead.
 */
class VideoEmbed
{
    /**
     * @return array{provider: string, label: string, src: string, tracksEnd: bool}|null
     */
    public static function resolve(?string $url): ?array
    {
        $parts = parse_url(trim((string) $url));
        if (! is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || empty($parts['host'])) {
            return null;
        }
        $host = preg_replace('/^(?:www|m)\./', '', strtolower($parts['host']));
        $path = $parts['path'] ?? '';
        parse_str($parts['query'] ?? '', $query);

        return match (true) {
            in_array($host, ['youtube.com', 'music.youtube.com', 'youtube-nocookie.com', 'youtu.be'], true) => self::youtube($host, $path, $query),
            in_array($host, ['vimeo.com', 'player.vimeo.com'], true) => self::vimeo($path, $query),
            $host === 'drive.google.com' => self::googleDrive($path, $query),
            default => null,
        };
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{provider: string, label: string, src: string, tracksEnd: bool}|null
     */
    private static function youtube(string $host, string $path, array $query): ?array
    {
        $id = $host === 'youtu.be'
            ? trim($path, '/')
            : ($path === '/watch' ? ($query['v'] ?? '') : (preg_match('~^/(?:embed|shorts|live|v)/([^/]+)~', $path, $match) ? $match[1] : ''));
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{11}$/', $id)) {
            return null;
        }
        $parameters = ['enablejsapi' => 1, 'rel' => 0, 'playsinline' => 1];
        $start = $query['t'] ?? $query['start'] ?? null;
        if (is_string($start) && preg_match('/^(\d+)s?$/', $start, $seconds)) {
            $parameters['start'] = (int) $seconds[1];
        }

        return ['provider' => 'youtube', 'label' => 'YouTube', 'src' => 'https://www.youtube-nocookie.com/embed/'.$id.'?'.http_build_query($parameters), 'tracksEnd' => true];
    }

    /**
     * @param  array<string, mixed>  $query
     * @return array{provider: string, label: string, src: string, tracksEnd: bool}|null
     */
    private static function vimeo(string $path, array $query): ?array
    {
        if (! preg_match('~^/(?:video/|channels/[^/]+/|groups/[^/]+/videos/)?(\d+)(?:/([a-f0-9]+))?/?$~', $path, $match)) {
            return null;
        }
        $parameters = ['dnt' => 1];
        $hash = $match[2] ?? ($query['h'] ?? null);
        if (is_string($hash) && preg_match('/^[a-f0-9]+$/', $hash)) {
            $parameters = ['h' => $hash, ...$parameters];
        }

        return ['provider' => 'vimeo', 'label' => 'Vimeo', 'src' => 'https://player.vimeo.com/video/'.$match[1].'?'.http_build_query($parameters), 'tracksEnd' => true];
    }

    /**
     * Google Drive's player cannot report when a video ends, so students confirm it themselves.
     *
     * @param  array<string, mixed>  $query
     * @return array{provider: string, label: string, src: string, tracksEnd: bool}|null
     */
    private static function googleDrive(string $path, array $query): ?array
    {
        $id = preg_match('~^/file/d/([^/]+)~', $path, $match) ? $match[1] : (in_array($path, ['/open', '/uc'], true) ? ($query['id'] ?? '') : '');
        if (! is_string($id) || ! preg_match('/^[A-Za-z0-9_-]{10,}$/', $id)) {
            return null;
        }

        return ['provider' => 'drive', 'label' => 'Google Drive', 'src' => 'https://drive.google.com/file/d/'.$id.'/preview', 'tracksEnd' => false];
    }
}
