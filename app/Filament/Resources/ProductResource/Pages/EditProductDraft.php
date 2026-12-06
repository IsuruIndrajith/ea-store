<?php

namespace App\Filament\Resources\ProductResource\Pages;

use App\Filament\Concerns\ContentDraftPage;
use App\Filament\Concerns\EditsContentDraft;

class EditProductDraft extends EditProduct implements ContentDraftPage
{
    use EditsContentDraft;

    protected function afterSave(): void {}
}
