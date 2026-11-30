<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\SetReviewResource;
use App\Models\SetReview;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class SetReviewController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $query = SetReview::query()->where('is_published', true);

        // Allow internal preview of unpublished reviews
        $key = (string) config('services.ea_store.internal_key');
        $isInternal = $key !== '' && hash_equals($key, (string) $request->header('X-Internal-Key', ''));
        if ($isInternal) {
            $query = SetReview::query();
        }

        return SetReviewResource::collection($query->latest()->get());
    }

    public function show(Request $request, string $slug): SetReviewResource
    {
        $key = (string) config('services.ea_store.internal_key');
        $isInternal = $key !== '' && hash_equals($key, (string) $request->header('X-Internal-Key', ''));
        $previewSecret = config('services.ea_store.preview_secret', '');
        $isPreview     = $previewSecret !== '' && hash_equals($previewSecret, (string) $request->query('preview_token', ''));

        $query = SetReview::where('slug', $slug);

        if (! $isInternal && ! $isPreview) {
            $query->where('is_published', true);
        }

        return new SetReviewResource($query->firstOrFail());
    }
}
