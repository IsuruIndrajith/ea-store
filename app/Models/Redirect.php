<?php

namespace App\Models;

use App\Support\ReservedSegments;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

class Redirect extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['is_active' => 'boolean', 'status_code' => 'integer'];
    }

    protected static function booted(): void
    {
        static::saving(function (self $r) {
            $r->from_path = self::normalise((string) $r->from_path);
            $r->to_path = self::normaliseTarget((string) $r->to_path);
            $r->validateRules();
        });
    }

    /** Leading slash, no host, query, fragment or trailing slash. */
    public static function normalise(string $path): string
    {
        $path = preg_replace('#^https?://[^/]+#i', '', trim($path)) ?? $path;
        $path = preg_split('/[?#]/', $path)[0];

        return '/'.trim($path, '/');
    }

    /** Target keeps its query string; absolute URLs are kept only for the frontend host. */
    public static function normaliseTarget(string $to): string
    {
        $to = trim($to);
        if (preg_match('#^https?://#i', $to)) {
            return $to;
        }

        return '/'.ltrim($to, '/');
    }

    /** Path part of a target, used to follow chains. Null when the host is not allowed. */
    private static function targetPath(string $to): ?string
    {
        if (preg_match('#^https?://#i', $to)) {
            $allowed = parse_url((string) config('services.frontend_url'), PHP_URL_HOST);
            $parts = parse_url($to);
            if (($parts['scheme'] ?? '') !== 'https' && ! app()->environment('local', 'testing')) {
                return null;
            }

            return strcasecmp((string) ($parts['host'] ?? ''), (string) $allowed) === 0 ? self::normalise($parts['path'] ?? '/') : null;
        }

        return str_starts_with($to, '//') ? null : self::normalise($to);
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    private function validateRules(): void
    {
        $from = $this->from_path;
        if ($from === '/' || in_array($from, ['/sitemap.xml', '/robots.txt'], true) || preg_match('#^/(api|admin)(/|$)#i', $from)) {
            $this->fail('from_path', 'This path is used by the site itself (home, sitemap, robots, /api, /admin) and cannot be redirected.');
        }
        if (! in_array((int) $this->status_code, [301, 302], true)) {
            $this->fail('status_code', 'Status must be 301 or 302.');
        }
        if (self::where('from_path', $from)->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))->exists()) {
            $this->fail('from_path', 'A redirect from this path already exists.');
        }
        $target = self::targetPath($this->to_path);
        if ($target === null) {
            $this->fail('to_path', 'Target must be a path starting with / or a https URL on the Top10EA site.');
        }
        if ($target === $from) {
            $this->fail('to_path', 'A redirect cannot point to itself.');
        }

        // Follow active redirects from the target; reaching $from means a loop.
        $map = self::where('is_active', true)->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))
            ->pluck('to_path', 'from_path')->all();
        for ($hops = 0; $hops < 20 && isset($map[$target]); $hops++) {
            $target = self::targetPath($map[$target]);
            if ($target === $from) {
                $this->fail('to_path', 'This would create a redirect loop through existing redirects.');
            }
            if ($target === null) {
                break;
            }
        }
    }
}
