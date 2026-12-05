<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Copies images served by ea-hub onto the ea_images disk so the store never depends on the hub host. */
class HubImageLocalizer
{
    public const MAX_BYTES = 5 * 1024 * 1024;

    /** Report for the current instance: images copied (or already present) and hub URLs that could not be copied. */
    public int $localized = 0;

    /** @var array<int, string> */
    public array $failedUrls = [];

    private const EXT = ['image/png' => 'png', 'image/jpeg' => 'jpg', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public static function isHubUrl(?string $url): bool
    {
        $origin = function (?string $u): ?string {
            $p = parse_url((string) $u);
            $scheme = strtolower($p['scheme'] ?? '');
            if (! in_array($scheme, ['http', 'https'], true) || empty($p['host'])) {
                return null;
            }

            return $scheme.'://'.strtolower($p['host']).':'.($p['port'] ?? ($scheme === 'https' ? 443 : 80));
        };
        $hub = $origin(config('services.hub.url'));

        return $hub !== null && $hub === $origin($url);
    }

    /** Local path on the ea_images disk for a source URL (stable: hash of the source path), without extension. */
    private function basePath(string $url, string $slug, string $dir): string
    {
        return $slug.'/'.$dir.'/hub-'.substr(sha1((string) parse_url($url, PHP_URL_PATH)), 0, 16);
    }

    /** @return array{body: string, ext: string}|null null when the host is foreign, or the download is bad. */
    public function fetch(string $url): ?array
    {
        if (! self::isHubUrl($url)) {
            return null;
        }
        try {
            $res = Http::connectTimeout(5)->timeout(15)->withoutRedirecting()->get($url);
            $body = $res->body();
            $mime = $res->successful() && $body !== '' && strlen($body) <= self::MAX_BYTES
                ? (new \finfo(FILEINFO_MIME_TYPE))->buffer($body) : null;
            if (isset(self::EXT[$mime])) {
                return ['body' => $body, 'ext' => self::EXT[$mime]];
            }
            Log::warning('Hub image rejected', ['url' => $url, 'status' => $res->status(), 'mime' => $mime]);
        } catch (Throwable $e) {
            Log::warning('Hub image download failed', ['url' => $url, 'error' => $e->getMessage()]);
        }

        return null;
    }

    /** Returns the local /images/eas/... URL, or the original URL when it cannot be localized. */
    public function localize(string $url, string $slug, string $dir = 'gallery'): string
    {
        if (! self::isHubUrl($url)) {
            return $url;
        }
        $disk = Storage::disk('ea_images');
        $base = $this->basePath($url, $slug, $dir);
        foreach (self::EXT as $ext) {
            if ($disk->exists("$base.$ext")) {
                $this->localized++;

                return "/images/eas/$base.$ext";
            }
        }
        $img = $this->fetch($url);
        if (! $img) {
            $this->failedUrls[$url] = $url;

            return $url;
        }
        $this->localized++;
        $disk->put("$base.{$img['ext']}", $img['body'], 'public');

        return "/images/eas/$base.{$img['ext']}";
    }

    public function markdown(?string $md, string $slug): ?string
    {
        if (! $md) {
            return $md;
        }

        return preg_replace_callback('/(!\[[^\]]*\]\()(https?:\/\/[^)\s]+)/', function ($m) use ($slug) {
            $u = $this->localize($m[2], $slug, 'content');

            // Markdown is rendered on the frontend host, so a local path must be made absolute.
            return $m[1].(str_starts_with($u, '/') ? rtrim(config('app.url'), '/').$u : $u);
        }, $md);
    }

    /** Localize every `url` in an images list and every markdown image inside a string/array tree. */
    public function images(array $images, string $slug): array
    {
        return array_map(function ($img) use ($slug) {
            if (is_array($img) && is_string($img['url'] ?? null)) {
                $img['url'] = $this->localize($img['url'], $slug);
            }

            return $img;
        }, $images);
    }

    public function markdownTree(mixed $v, string $slug): mixed
    {
        if (is_string($v)) {
            return $this->markdown($v, $slug);
        }

        return is_array($v) ? array_map(fn ($x) => $this->markdownTree($x, $slug), $v) : $v;
    }
}
