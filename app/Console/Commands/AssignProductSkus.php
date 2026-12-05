<?php

namespace App\Console\Commands;

use App\Models\Product;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class AssignProductSkus extends Command
{
    protected $signature = 'products:assign-skus {--dry-run : List only (this is the default)} {--apply : Write the SKUs}';

    protected $description = 'List (default) or assign sequential EA IDs (SKUs) to products without one, in creation order';

    public function handle(): int
    {
        $apply = $this->option('apply') && ! $this->option('dry-run');
        $this->info($apply ? 'APPLY mode' : 'DRY RUN (nothing is changed; use --apply to write)');

        try {
            DB::transaction(function () use ($apply) {
                $n = Product::nextSkuNumber();
                $rows = [];
                $products = Product::where(fn ($q) => $q->whereNull('sku')->orWhere('sku', ''))->orderBy('created_at')->orderBy('id')->lockForUpdate()->get();
                foreach ($products as $p) {
                    $sku = Product::formatSku($n++);
                    $rows[] = [$p->id, $p->name, $p->status, (string) $p->created_at, $sku];
                    if ($apply) {
                        $p->update(['sku' => $sku]);
                    }
                }
                $this->table(['id', 'name', 'status', 'created_at', 'sku'], $rows);
                $this->info($apply
                    ? count($rows).' SKUs written.'
                    : 'Dry run: '.count($rows).' SKUs proposed, nothing written. Re-run with --apply.');
            });
        } catch (\DomainException $e) {
            $this->error($e->getMessage().' Nothing was written.');

            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
