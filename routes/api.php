<?php

use App\Http\Controllers\AdminController;
use App\Http\Controllers\AuthController;
use App\Http\Controllers\ContactController;
use App\Http\Controllers\ContentController;
use App\Http\Controllers\DonationsController;
use App\Http\Controllers\HospitalsController;
use App\Http\Controllers\LocationsController;
use App\Http\Controllers\MetaController;
use App\Http\Controllers\NotificationsController;
use App\Http\Controllers\PostsController;
use App\Http\Controllers\ProfileController;
use App\Http\Controllers\ReportsController;
use App\Http\Controllers\RequestsController;
use Illuminate\Support\Facades\Route;

// Public health & meta
Route::get('/health', [MetaController::class, 'health']);
Route::get('/meta/labels', [MetaController::class, 'labels']);
Route::get('/meta/messages', [MetaController::class, 'messages']);
Route::get('/force-update', [MetaController::class, 'forceUpdate']);
Route::get('/meta/app-config', [MetaController::class, 'forceUpdate']);

// Public locations & content
Route::get('/locations/governorates', [LocationsController::class, 'governorates']);
Route::get('/locations/governorates/{id}/districts', [LocationsController::class, 'districts']);
Route::get('/content', [ContentController::class, 'list']);
Route::get('/content/{slug}', [ContentController::class, 'show']);

// Auth (rate limited)
Route::middleware('rate.auth')->group(function () {
    Route::post('/auth/register', [AuthController::class, 'register']);
    Route::post('/auth/login', [AuthController::class, 'login']);
    Route::post('/auth/guest', [AuthController::class, 'guest']);
    Route::post('/auth/refresh', [AuthController::class, 'refresh']);
    Route::post('/auth/forgot-password', [AuthController::class, 'forgot']);
    Route::post('/auth/reset-password', [AuthController::class, 'reset']);
});

// Authenticated user routes
Route::middleware('jwt.auth')->group(function () {
    Route::get('/home', [MetaController::class, 'home']);

    // Profile & FCM (guests may read their profile; writes need a real account)
    Route::patch('/fcm-token', [ProfileController::class, 'updateFcmToken'])->middleware('registered.only');
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::patch('/profile', [ProfileController::class, 'update'])->middleware('registered.only');
    Route::post('/profile/avatar', [ProfileController::class, 'updateAvatar'])->middleware(['registered.only', 'rate.action:upload,10,60']);
    Route::delete('/profile/avatar', [ProfileController::class, 'removeAvatar'])->middleware('registered.only');
    Route::post('/profile/change-password', [ProfileController::class, 'changePassword'])->middleware('registered.only');
    Route::get('/profile/donations', [ProfileController::class, 'donations']);
    Route::delete('/profile', [ProfileController::class, 'destroy'])->middleware('registered.only');

    // Hospitals
    Route::get('/hospitals', [HospitalsController::class, 'index']);

    // Blood requests & pledges
    Route::get('/pledges/mine', [RequestsController::class, 'myPledges']);
    Route::post('/requests', [RequestsController::class, 'store'])->middleware(['registered.only', 'rate.action:request-create,5,60']);
    Route::get('/requests', [RequestsController::class, 'index']);
    Route::get('/requests/mine', [RequestsController::class, 'mine']);
    Route::get('/requests/{id}', [RequestsController::class, 'show']);
    Route::patch('/requests/{id}', [RequestsController::class, 'update'])->middleware('registered.only');
    Route::delete('/requests/{id}', [RequestsController::class, 'destroy'])->middleware('registered.only');
    Route::get('/requests/{id}/pledges', [RequestsController::class, 'pledges']);
    Route::post('/requests/{id}/pledge', [RequestsController::class, 'pledge'])->middleware(['registered.only', 'rate.action:pledge,30,60']);
    Route::patch('/requests/{id}/pledge', [RequestsController::class, 'changePledge'])->middleware(['registered.only', 'rate.action:pledge-change,30,60']);

    // Community posts & reactions
    Route::post('/posts', [PostsController::class, 'store'])->middleware(['registered.only', 'rate.action:post-create,10,60']);
    Route::get('/posts', [PostsController::class, 'index']);
    Route::get('/posts/{id}', [PostsController::class, 'show']);
    Route::patch('/posts/{id}', [PostsController::class, 'update'])->middleware('registered.only');
    Route::delete('/posts/{id}', [PostsController::class, 'destroy'])->middleware('registered.only');
    Route::put('/posts/{id}/reaction', [PostsController::class, 'react'])->middleware('registered.only');

    // Reports
    Route::post('/posts/{id}/report', [ReportsController::class, 'store'])->middleware(['registered.only', 'rate.action:report,20,60']);
    Route::post('/requests/{id}/report', [ReportsController::class, 'store'])->middleware(['registered.only', 'rate.action:report,20,60']);

    // Notifications
    Route::get('/notifications', [NotificationsController::class, 'index']);
    Route::post('/notifications/read', [NotificationsController::class, 'markRead'])->middleware('registered.only');

    // Donations & ticker
    Route::get('/donations', [DonationsController::class, 'index']);
    Route::get('/donations/recent-ticker', [DonationsController::class, 'ticker']);
    Route::get('/donations/{id}', [DonationsController::class, 'show']);
    Route::post('/donations/{id}/receipt', [DonationsController::class, 'addReceipt'])->middleware(['registered.only', 'rate.action:upload,10,60']);

    // Contact
    Route::post('/contact', [ContactController::class, 'store'])->middleware(['registered.only', 'rate.action:contact,5,60']);
    Route::get('/contact/mine', [ContactController::class, 'mine']);
});

// Publicly served uploaded images (matching Node.js /admin/uploads/:filename)
Route::get('/admin/uploads/{filename}', [AdminController::class, 'serveUpload'])
    ->where('filename', '[A-Za-z0-9._-]+');

// Admin API
Route::prefix('admin/api')->group(function () {
    Route::post('/login', [AdminController::class, 'login'])->middleware('rate.auth');

    Route::middleware('admin.only')->group(function () {
        Route::get('/profile', [AdminController::class, 'profile']);
        Route::get('/stats', [AdminController::class, 'stats']);

        Route::get('/force-update', [AdminController::class, 'getAppConfig']);
        Route::put('/force-update', [AdminController::class, 'updateAppConfig']);
        Route::get('/app-config', [AdminController::class, 'getAppConfig']);
        Route::put('/app-config', [AdminController::class, 'updateAppConfig']);

        Route::get('/ticker-settings', [AdminController::class, 'getTickerSettings']);
        Route::patch('/ticker-settings', [AdminController::class, 'updateTickerSettings']);

        Route::get('/locations/governorates', [AdminController::class, 'listGovernorates']);
        Route::post('/locations/governorates', [AdminController::class, 'createGovernorate']);
        Route::put('/locations/governorates/{id}', [AdminController::class, 'updateGovernorate']);
        Route::delete('/locations/governorates/{id}', [AdminController::class, 'deleteGovernorate']);
        Route::get('/locations/governorates/{id}/districts', [AdminController::class, 'listDistricts']);
        Route::post('/locations/districts', [AdminController::class, 'createDistrict']);
        Route::put('/locations/districts/{id}', [AdminController::class, 'updateDistrict']);
        Route::delete('/locations/districts/{id}', [AdminController::class, 'deleteDistrict']);

        Route::get('/hospitals', [AdminController::class, 'listHospitals']);
        Route::post('/hospitals', [AdminController::class, 'createHospital']);
        Route::put('/hospitals/{id}', [AdminController::class, 'updateHospital']);
        Route::delete('/hospitals/{id}', [AdminController::class, 'deleteHospital']);

        Route::delete('/users/{id}', [AdminController::class, 'deleteUser']);

        Route::get('/content/{slug}', [AdminController::class, 'readContent']);
        Route::put('/content/{slug}', [AdminController::class, 'saveContent']);

        Route::get('/donations', [AdminController::class, 'listDonations']);
        Route::post('/donations', [AdminController::class, 'createDonation']);
        Route::get('/donations/{id}', [AdminController::class, 'showDonation']);
        Route::put('/donations/{id}', [AdminController::class, 'updateDonation']);
        Route::delete('/donations/{id}', [AdminController::class, 'deleteDonation']);
        Route::post('/donations/{id}/updates', [AdminController::class, 'addDonationUpdate']);

        Route::get('/contact/unread-count', [AdminController::class, 'contactUnreadCount']);
        Route::get('/contact', [AdminController::class, 'listContacts']);
        Route::patch('/contact/{id}/read', [AdminController::class, 'markContactRead']);
        Route::patch('/contact/{id}/reply', [AdminController::class, 'replyContact']);

        Route::get('/users', fn (\Illuminate\Http\Request $r) => app(AdminController::class)->listKind($r, 'users'));
        Route::get('/requests', fn (\Illuminate\Http\Request $r) => app(AdminController::class)->listKind($r, 'requests'));
        Route::get('/posts', fn (\Illuminate\Http\Request $r) => app(AdminController::class)->listKind($r, 'posts'));
    });
});

// Admin UI static dashboard (served from resources/admin-ui so /admin/api/* is never shadowed)
Route::get('/admin/{file?}', function (?string $file = 'index.html') {
    $safe = basename($file ?: 'index.html');
    $path = resource_path('admin-ui/' . $safe);
    if (!is_file($path)) {
        abort(404);
    }
    $mime = match (pathinfo($path, PATHINFO_EXTENSION)) {
        'html' => 'text/html; charset=utf-8',
        'css' => 'text/css; charset=utf-8',
        'js' => 'application/javascript; charset=utf-8',
        'png' => 'image/png',
        'jpg', 'jpeg' => 'image/jpeg',
        'svg' => 'image/svg+xml',
        default => 'application/octet-stream',
    };
    return response()->file($path, [
        'Content-Type' => $mime,
        'Content-Security-Policy' => "default-src 'self'; script-src 'self'; style-src 'self' https://fonts.googleapis.com; font-src 'self' https://fonts.gstatic.com; object-src 'none'; frame-ancestors 'none'; base-uri 'self'",
        'X-Content-Type-Options' => 'nosniff',
    ]);
})->where('file', '[A-Za-z0-9._-]+');
