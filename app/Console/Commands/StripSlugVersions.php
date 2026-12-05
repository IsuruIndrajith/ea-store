<?php

namespace App\Console\Commands;

use App\Models\Product;
use App\Support\SlugVersion;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class StripSlugVersions extends Command
{
    protected $signature = 'products:strip-slug-versions {--dry-run : List only (this is the default)} {--apply : Rename and create 301 redirects}';

    protected $description = 'List (default) or apply version-free slugs for products whose slug contains a version token (patterns: config/slugs.php)';

    public function handle(): int
    {
        $apply = $this->option('apply') && ! $this->option('dry-run');
        $this->info($apply ? 'APPLY mode' : 'DRY RUN (nothing is changed; use --apply to write)');

        $rows = Product::orderBy('id')->get()->filter(fn (Product $p) => SlugVersion::hasVersion($p->slug))
            ->map(fn (Product $p) => ['p' => $p, 'new' => SlugVersion::strip($p->slug)]);
        $targets = $rows->countBy('new');
        $taken = Product::pluck('slug')->flip();

        $table = [];
        $renamed = 0;
        foreach ($rows as $r) {
            /** @var Product $p */
            $p = $r['p'];
            $old = $p->slug;
            $why = match (true) {
                $r['new'] === '' => 'empty result',
                $targets[$r['new']] > 1 => 'two products propose the same slug',
                isset($taken[$r['new']]) => 'slug already used by another product',
                default => null,
            };
            if (! $why && $apply) {
                DB::transaction(fn () => $p->update(['slug' => $r['new']])); // model event creates the 301 in the same transaction
                $renamed++;
            }
            $table[] = [$p->id, $p->status, $old, $r['new'], $why ? "COLLISION: $why (skipped)" : ($apply ? 'renamed' : 'ok')];
        }

        $table ? $this->table(['id', 'status', 'old slug', 'proposed slug', 'result'], $table) : $this->line('No slug contains a version token.');
        $this->line(count($table).' product(s) with a version token, '.collect($table)->filter(fn ($t) => str_starts_with($t[4], 'COLLISION'))->count().' collision(s), '.$renamed.' renamed.');

        return self::SUCCESS;
    }
}
