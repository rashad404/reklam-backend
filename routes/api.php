<?php

use App\Http\Controllers\Api\AdController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AdUnitController;
use App\Http\Controllers\Api\AdvertiserController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BannerGeneratorController;
use App\Http\Controllers\Api\CampaignController;
use App\Http\Controllers\Api\PublisherController;
use App\Http\Controllers\Api\ServeController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\StatsController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\UploadController;
use App\Http\Controllers\Api\WorkspaceController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Auth Routes
|--------------------------------------------------------------------------
*/
Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/auth/wallet/callback', [AuthController::class, 'walletCallback'])->middleware('throttle:20,1');

Route::middleware('auth:sanctum')->group(function () {
    Route::get('/workspace/preview/{unit}', [ServeController::class, 'preview']);
    Route::patch('/campaigns/{campaign}/source', [WorkspaceController::class, 'source']);
    Route::get('/workspace/inventory', [WorkspaceController::class, 'inventory']);
    Route::get('/workspace/{role}', [WorkspaceController::class, 'report'])->whereIn('role', ['publisher', 'advertiser']);
    Route::post('/workspace/block', [WorkspaceController::class, 'block']);
    Route::post('/campaigns/{campaign}/duplicate', [WorkspaceController::class, 'duplicate'])->middleware('throttle:20,1');
    Route::get('/auth/user', [AuthController::class, 'user']);
    Route::post('/auth/sync-from-wallet', [AuthController::class, 'syncFromWallet']);
    Route::post('/auth/logout', [AuthController::class, 'logout']);

    Route::get('/support', [SupportController::class, 'index']);
    Route::post('/support', [SupportController::class, 'store'])->middleware('throttle:5,1');

    // Upload & Generate
    Route::post('/upload/image', [UploadController::class, 'image']);
    Route::post('/generate/banner', [BannerGeneratorController::class, 'generate'])->middleware('throttle:5,1');

    /*
    |--------------------------------------------------------------------------
    | Advertiser Routes
    |--------------------------------------------------------------------------
    */
    Route::get('/advertiser/dashboard', [AdvertiserController::class, 'dashboard']);
    Route::post('/advertiser/register', [AdvertiserController::class, 'register']);
    Route::post('/advertiser/deposit', fn () => response()->json(['message' => 'Payments are unavailable in this release.'], 503));

    Route::get('/campaigns', [CampaignController::class, 'index']);
    Route::post('/campaigns', [CampaignController::class, 'store']);
    Route::delete('/campaigns/{campaign}', [CampaignController::class, 'destroy']);
    Route::get('/campaigns/{campaign}', [CampaignController::class, 'show']);
    Route::put('/campaigns/{campaign}', [CampaignController::class, 'update']);
    Route::patch('/campaigns/{campaign}/status', [CampaignController::class, 'updateStatus']);
    Route::get('/campaigns/{campaign}/stats', [CampaignController::class, 'stats']);

    Route::get('/ads', [AdController::class, 'index']);
    Route::post('/ads', [AdController::class, 'store']);
    Route::put('/ads/{ad}', [AdController::class, 'update']);
    Route::delete('/ads/{ad}', [AdController::class, 'destroy']);

    // Stats
    Route::get('/stats/advertiser', [StatsController::class, 'advertiserOverview']);
    Route::get('/stats/campaign/{campaignId}', [StatsController::class, 'campaignStats']);
    Route::get('/stats/publisher', [StatsController::class, 'publisherOverview']);
    Route::get('/stats/site/{siteId}', [StatsController::class, 'siteStats']);
    Route::get('/stats/ad-unit/{adUnitId}', [StatsController::class, 'adUnitStats']);

    /*
    |--------------------------------------------------------------------------
    | Publisher Routes
    |--------------------------------------------------------------------------
    */
    Route::get('/publisher/dashboard', [PublisherController::class, 'dashboard']);
    Route::get('/sites', [SiteController::class, 'index']);
    Route::post('/sites', [SiteController::class, 'store'])->middleware('throttle:20,1');
    Route::get('/sites/{site}', [SiteController::class, 'show']);
    Route::put('/sites/{site}', [SiteController::class, 'update']);
    Route::post('/sites/{site}/verify', [SiteController::class, 'verify'])->middleware('throttle:10,1');
    Route::post('/sites/{site}/resubmit', [SiteController::class, 'resubmit'])->middleware('throttle:10,1');
    Route::get('/publisher/earnings', [PublisherController::class, 'earnings']);
    Route::post('/publisher/withdraw', fn () => response()->json(['message' => 'Payments are unavailable in this release.'], 503));

    Route::get('/ad-units', [AdUnitController::class, 'index']);
    Route::post('/ad-units', [AdUnitController::class, 'store']);
    Route::put('/ad-units/{adUnit}', [AdUnitController::class, 'update']);
    Route::delete('/ad-units/{adUnit}', [AdUnitController::class, 'destroy']);
    Route::get('/ad-units/{adUnit}/code', [AdUnitController::class, 'code']);

    /*
    |--------------------------------------------------------------------------
    | Admin Routes
    |--------------------------------------------------------------------------
    */
    Route::middleware('admin')->prefix('admin')->group(function () {
        Route::get('/support', [SupportController::class, 'queue']);
        Route::patch('/support/{ticket}', [SupportController::class, 'reply'])->whereNumber('ticket');
        Route::get('/dashboard', [AdminController::class, 'dashboard']);
        Route::get('/sites', [AdminController::class, 'sites']);
        Route::patch('/sites/{site}/approve', [AdminController::class, 'approveSite']);
        Route::get('/ads', [AdminController::class, 'ads']);
        Route::patch('/ads/{ad}/approve', [AdminController::class, 'approveAd']);
    });
});

/*
|--------------------------------------------------------------------------
| Ad Serving Routes (Public, no auth)
|--------------------------------------------------------------------------
*/
Route::get('/serve', [ServeController::class, 'serve'])->middleware('throttle:120,1');
Route::post('/track/activation', [ServeController::class, 'trackActivation']);
Route::post('/track/viewable', [ServeController::class, 'trackViewable']);
Route::post('/track/impression', [ServeController::class, 'trackImpression']);
Route::get('/track/click/{adId}', [ServeController::class, 'trackClick']);
