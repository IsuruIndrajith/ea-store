<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BundleController;
use App\Http\Controllers\Api\BundleSyncController;
use App\Http\Controllers\Api\CategoryController;
use App\Http\Controllers\Api\CheckoutClickController;
use App\Http\Controllers\Api\CheckoutController;
use App\Http\Controllers\Api\CurrencyPairController;
use App\Http\Controllers\Api\EaCategoryController;
use App\Http\Controllers\Api\LicenseDownloadController;
use App\Http\Controllers\Api\ProductController;
use App\Http\Controllers\Api\ProductSyncController;
use App\Http\Controllers\Api\ProductTaxonomyController;
use App\Http\Controllers\Api\RedirectController;
use App\Http\Controllers\Api\SetReviewController;
use App\Http\Controllers\Api\SetReviewSyncController;
use App\Http\Controllers\Api\SignalRankingController;
use App\Http\Controllers\Api\SitemapController;
use App\Http\Controllers\Api\StripeWebhookController;
use Illuminate\Support\Facades\Route;

// Internal sync endpoints (EA Hub → EA Store)
Route::middleware('internal.api')->group(function () {
    Route::post('/internal/products/sync', ProductSyncController::class);
    Route::post('/internal/products/{slug}/taxonomy', ProductTaxonomyController::class);
    Route::post('/internal/set-reviews/sync', SetReviewSyncController::class);
    Route::post('/internal/bundles/sync', BundleSyncController::class);
});

Route::get('/products', [ProductController::class, 'index']);
Route::get('/products/{slug}', [ProductController::class, 'show']);
Route::post('/products/{slug}/buy-click', [CheckoutClickController::class, 'store'])->middleware('throttle:10,1');
Route::get('/set-reviews', [SetReviewController::class, 'index']);
Route::get('/set-reviews/{slug}', [SetReviewController::class, 'show']);
Route::get('/memberships', [BundleController::class, 'memberships']);
Route::get('/memberships/{slug}', [BundleController::class, 'membership']);
Route::get('/bundles', [BundleController::class, 'bundles']);
Route::get('/bundles/{slug}', [BundleController::class, 'bundle']);
Route::get('/signal-rankings', [SignalRankingController::class, 'index']);
Route::get('/signal-rankings/{slug}', [SignalRankingController::class, 'show']);
Route::get('/sitemap', SitemapController::class);
Route::get('/redirects', [RedirectController::class, 'index']);
Route::get('/categories', [CategoryController::class, 'index']);
Route::get('/ea-categories', [EaCategoryController::class, 'index']);
Route::get('/currency-pairs', [CurrencyPairController::class, 'index']);

Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:5,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/stripe/webhook', StripeWebhookController::class)->middleware('throttle:100,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/me/orders', [AccountController::class, 'orders']);
    Route::get('/me/licenses/{license}/download', LicenseDownloadController::class);
    Route::post('/checkout', [CheckoutController::class, 'store']);
});
