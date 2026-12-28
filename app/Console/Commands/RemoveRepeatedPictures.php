<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Models\SetReview;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * One picture is often stored twice under different names (ea-hub original, ea-hub "web" copy, editor upload).
 * Product page: a gallery picture that is also in the text leaves the gallery.
 * Settings page: a screenshot that is also in the gallery leaves the text.
 */
class RemoveRepeatedPictures extends Command
{
    protected $signature = 'pictures:remove-repeats {--slug= : Only this product (and its set review)} {--apply : Write changes (default is a dry run)}';

    protected $description = 'Show every picture only once on product pages and set reviews. Image files are never deleted.';

    private const IMAGE = '!\[[^\]]*\]\(([^)\s]+)[^)]*\)';

    private const SIDE = 160;

    /** @var array<string, array{0: float, 1: string}|null> shape and one brightness byte per pixel */
    private array $prints = [];

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');
        $this->info($apply ? 'APPLY mode' : 'DRY RUN (nothing is changed; use --apply)');
        $slug = $this->option('slug');
        $removed = 0;

        foreach (Product::query()->when($slug, fn ($q) => $q->where('slug', $slug))->get() as $p) {
            $ext = $p->extended ?? [];
            preg_match_all('~'.self::IMAGE.'~', (string) ($ext['description_md'] ?? ''), $m);
            $rows = is_array($ext['images'] ?? null) ? $ext['images'] : [];
            $kept = $this->unique($rows, $m[1], "[{$p->slug}] product gallery");
            if (count($kept) < count($rows)) {
                $removed += count($rows) - count($kept);
                $ext['images'] = $kept;
                $apply && $p->update(['extended' => $ext]);
            }
            $this->prints = [];
        }

        foreach (SetReview::query()->when($slug, fn ($q) => $q->where('product_slug', $slug))->get() as $sr) {
            $before = $ct = $sr->content ?? [];
            $mine = is_array($ct['editor_images'] ?? null) ? $ct['editor_images'] : [];
            $hub = is_array($ct['images'] ?? null) ? $ct['images'] : [];
            if ($hub) {
                $ct['images'] = $this->unique($hub, array_column($mine, 'url'), "[{$sr->slug}] ea-hub screenshot");
                $removed += count($hub) - count($ct['images']);
            }
            $gallery = array_column([...$mine, ...array_filter($ct['images'] ?? [], fn ($i) => ($i['section'] ?? null) === 'set_file')], 'url');
            foreach ($ct as $k => $v) {
                if (! in_array($k, ['images', 'editor_images'], true)) {
                    $ct[$k] = $this->stripText($v, $gallery, "[{$sr->slug}] $k", $removed);
                }
            }
            if ($apply && $ct !== $before) {
                $sr->update(['content' => $ct]);
            }
            $this->prints = [];
        }
        $this->info(($apply ? 'Removed' : 'Would remove')." $removed repeated picture(s).");

        return self::SUCCESS;
    }

    /** Rows whose picture is neither in $shown nor in an earlier row. */
    private function unique(array $rows, array $shown, string $where): array
    {
        $kept = [];
        foreach ($rows as $row) {
            $url = (string) ($row['url'] ?? '');
            if ($twin = $this->twin($url, $shown)) {
                $this->line("$where: remove $url (same picture as $twin)");

                continue;
            }
            $shown[] = $url;
            $kept[] = $row;
        }

        return $kept;
    }

    private function stripText(mixed $v, array $gallery, string $where, int &$removed): mixed
    {
        if (is_array($v)) {
            return array_map(function ($x) use ($gallery, $where, &$removed) {
                return $this->stripText($x, $gallery, $where, $removed);
            }, $v);
        }
        if (! is_string($v)) {
            return $v;
        }
        $out = preg_replace_callback('~'.self::IMAGE.'~', function ($m) use ($gallery, $where, &$removed) {
            if (! $twin = $this->twin($m[1], $gallery)) {
                return $m[0];
            }
            $this->line("$where: remove $m[1] (same picture as $twin)");
            $removed++;

            return '';
        }, $v);

        return $out === $v ? $v : trim(preg_replace('/\n[ \t]*(?:\n[ \t]*){2,}/', "\n\n", $out));
    }

    private function twin(string $url, array $others): ?string
    {
        foreach ($others as $o) {
            if ($url !== '' && ($o === $url || $this->same($this->fingerprint($url), $this->fingerprint((string) $o)))) {
                return $o;
            }
        }

        return null;
    }

    /** Same shape, and no pixel clearly different: re-saved copies pass, two screenshots of the same table do not. */
    private function same(?array $a, ?array $b): bool
    {
        if (! $a || ! $b || abs($a[0] / $b[0] - 1) > 0.02) {
            return false;
        }
        for ($i = 0; $i < self::SIDE ** 2; $i++) {
            if (abs(ord($a[1][$i]) - ord($b[1][$i])) > 24) {
                return false;
            }
        }

        return true;
    }

    /** Width/height and the brightness of a small copy; null when the store does not hold the file. */
    private function fingerprint(string $url): ?array
    {
        return $this->prints[$url] ??= (function () use ($url) {
            $disk = Storage::disk('ea_images');
            $path = (string) parse_url($url, PHP_URL_PATH); // the text holds full URLs, the galleries hold paths
            $rel = str_starts_with($path, '/images/eas/') ? substr($path, strlen('/images/eas/')) : null;
            $img = $rel && $disk->exists($rel) ? @imagecreatefromstring((string) $disk->get($rel)) : false;
            if (! $img) {
                return null;
            }
            $small = imagecreatetruecolor(self::SIDE, self::SIDE);
            imagefill($small, 0, 0, 0xFFFFFF);
            imagecopyresampled($small, $img, 0, 0, 0, 0, self::SIDE, self::SIDE, imagesx($img), imagesy($img));
            $grey = '';
            for ($y = 0; $y < self::SIDE; $y++) {
                for ($x = 0; $x < self::SIDE; $x++) {
                    $c = imagecolorat($small, $x, $y);
                    $grey .= chr(intdiv(($c >> 16 & 255) * 3 + ($c >> 8 & 255) * 6 + ($c & 255), 10));
                }
            }

            return [imagesx($img) / imagesy($img), $grey];
        })();
    }
}
