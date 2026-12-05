<?php

namespace App\Models;

use App\Support\SlugVersion;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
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
            $r->assertSafeTarget((string) $r->to_path);
            $r->from_path = self::normalise((string) $r->from_path);
            $r->to_path = self::normaliseTarget((string) $r->to_path);
            $r->status_code ??= 301;
            $r->validateRules();
        });
    }

    /**
     * A published product moved from /product/$old to /product/$new: 301 old -> new, no chains, no loops.
     * Rows pointing at $old are re-pointed at $new; a row from $new (moving back) is removed.
     */
    public static function productMoved(string $old, string $new): void
    {
        [$from, $to] = ['/product/'.$old, '/product/'.$new];
        DB::transaction(function () use ($from, $to) {
            self::where('from_path', $to)->delete();
            self::where('to_path', $from)->get()->each->update(['to_path' => $to]);
            self::updateOrCreate(['from_path' => $from], ['to_path' => $to, 'status_code' => 301, 'is_active' => true]);
        });
    }

    /** The product an active /product/{slug} redirect points to (a renamed product's old slug), or null. */
    public static function productBehind(string $slug): ?Product
    {
        $row = self::where('from_path', '/product/'.$slug)->where('is_active', true)->first();
        $target = $row ? self::targetPath($row->to_path) : null;

        return $target && preg_match('#^/product/([^/]+)$#', $target, $m) ? Product::where('slug', $m[1])->first() : null;
    }

    /**
     * Hub re-sync with an old slug: the product it was renamed to. Claimable only when the redirect is the version-strip rename
     * (strip(old slug) is the current slug) and the product is unowned or already this external_id.
     * Returns the product, false when it is owned by another external_id (never attach or take the URL), null for no match.
     */
    public static function claimableBehind(string $slug, ?string $ext): Product|false|null
    {
        $p = self::productBehind($slug);
        if (! $p) {
            return null;
        }
        if ($p->external_id !== null && $p->external_id !== $ext) {
            return false;
        }

        return SlugVersion::strip($slug) === $p->slug ? $p : null;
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

            return strcasecmp((string) ($parts['host'] ?? ''), (string) $allowed) === 0 ? self::normalise($parts['path'] ?? '/') : null;
        }

        return str_starts_with($to, '//') ? null : self::normalise($to);
    }

    private function fail(string $field, string $msg): never
    {
        throw ValidationException::withMessages([$field => $msg]);
    }

    /** Raw input check: browsers read "/\x" and "//x" as another host; control chars break the Location header. */
    private function assertSafeTarget(string $to): void
    {
        if (preg_match('/[\x00-\x1F\x7F\\\\]/', $to) || str_starts_with(trim($to), '//')) {
            $this->fail('to_path', 'Target must not contain backslashes or control characters, or start with //.');
        }
    }

    private function validateRules(): void
    {
        $from = $this->from_path;
        if ($from === '/' || in_array($from, ['/sitemap.xml', '/robots.txt'], true) || preg_match('#^/(api|admin)(/|$)#i', $from)) {
            $this->fail('from_path', 'This path is used by the site itself (home, sitemap, robots, /api, /admin) and cannot be redirected.');
        }
        if (strlen($from) > 191) {
            $this->fail('from_path', 'Path is too long (max 191 characters).');
        }
        if (! in_array((int) $this->status_code, [301, 302], true)) {
            $this->fail('status_code', 'Status must be 301 or 302.');
        }
        if (self::where('from_path', $from)->when($this->exists, fn ($q) => $q->whereKeyNot($this->getKey()))->exists()) {
            $this->fail('from_path', 'A redirect from this path already exists.');
        }
        $target = self::targetPath($this->to_path);
        if ($target === null) {
            $this->fail('to_path', 'Target must be a path starting with / or an absolute URL on the Top10EA site.');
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
