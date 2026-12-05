<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Services\HubImageLocalizer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class LocalizeHubImages extends Command
{
    protected $signature = 'products:localize-hub-images {--slug= : Only this product} {--apply : Write changes (default is a dry run)}';

    protected $description = 'Download hub-hosted product images into the ea_images disk and remove duplicate gallery rows';

    public function handle(HubImageLocalizer $loc): int
    {
        $apply = (bool) $this->option('apply');
        $disk = Storage::disk('ea_images');
        $this->info($apply ? 'APPLY mode' : 'DRY RUN (nothing is changed; use --apply)');

        $products = Product::query()->when($this->option('slug'), fn ($q, $s) => $q->where('slug', $s))->get();
        foreach ($products as $p) {
            $ext = $p->extended ?? [];
            $kept = [];
            $seen = [];
            $dead = [];
            foreach ($ext['images'] ?? [] as $row) {
                $url = (string) ($row['url'] ?? '');
                $hash = null;
                if (HubImageLocalizer::isHubUrl($url)) {
                    $img = $loc->fetch($url);
                    if (! $img) {
                        $dead[] = $row;

                        continue;
                    }
                    $hash = md5($img['body']);
                    $this->line("[{$p->slug}] download $url");
                } elseif (str_starts_with($url, '/images/eas/')) {
                    $rel = substr($url, strlen('/images/eas/'));
                    $hash = $disk->exists($rel) ? md5((string) $disk->get($rel)) : null;
                }
                if ($hash !== null && isset($seen[$hash])) {
                    $this->warn("[{$p->slug}] remove duplicate row $url");

                    continue;
                }
                // Write the file only for rows that survive dedupe, so dropped rows leave no orphans.
                if ($apply && HubImageLocalizer::isHubUrl($url)) {
                    $row['url'] = $loc->localize($url, $p->slug);
                }
                $hash !== null && $seen[$hash] = true;
                $kept[] = $row;
            }
            foreach ($dead as $row) {
                $twin = collect($kept)->contains(fn ($k) => str_starts_with((string) ($k['url'] ?? ''), '/images/eas/')
                    && ($k['alt_text'] ?? '') === ($row['alt_text'] ?? '') && ($k['section'] ?? '') === ($row['section'] ?? ''));
                if ($twin) {
                    $this->warn("[{$p->slug}] remove dead hub row {$row['url']} (local copy exists)");
                } else {
                    $this->error("[{$p->slug}] keep dead hub row {$row['url']} (no local copy)");
                    $kept[] = $row;
                }
            }
            if (isset($ext['description_md'])) {
                $md = $apply ? $loc->markdown($ext['description_md'], $p->slug) : $ext['description_md'];
                if (! $apply && preg_match('/!\[[^\]]*\]\((https?:\/\/[^)\s]+)/', $md, $m) && HubImageLocalizer::isHubUrl($m[1])) {
                    $this->line("[{$p->slug}] would rewrite hub images in description_md");
                }
                $ext['description_md'] = $md;
            }
            if ($apply) {
                $ext['images'] = array_values($kept);
                $p->extended = $ext;
                $p->save();
            }
        }

        return self::SUCCESS;
    }
}
