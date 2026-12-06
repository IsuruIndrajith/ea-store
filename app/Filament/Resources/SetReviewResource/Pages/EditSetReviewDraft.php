<?php

namespace App\Filament\Resources\SetReviewResource\Pages;

use App\Filament\Concerns\ContentDraftPage;
use App\Filament\Concerns\EditsContentDraft;

class EditSetReviewDraft extends EditSetReview implements ContentDraftPage
{
    use EditsContentDraft;
}
