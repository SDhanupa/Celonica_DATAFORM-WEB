<?php

use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| The GraphQL endpoint is handled by Lighthouse via its own route.
| Additional REST-style API routes can be placed here.
|
*/

use App\Http\Controllers\ImageUploadController;

// Health check
Route::get('/health', fn() => response()->json(['status' => 'ok', 'service' => 'Ceylonica Admin API']));

// Machine-to-machine integration: keys grant only these two read-only endpoints.
Route::prefix('v1')->middleware(['throttle:180,1,location-api-ip', \App\Http\Middleware\LocationApiKey::class])->group(function () {
    Route::get('/gn/{code}', [\App\Http\Controllers\LocationApiController::class, 'show']);
    Route::get('/locations/resolve', [\App\Http\Controllers\LocationApiController::class, 'resolve']);
});

use App\Http\Controllers\IndustrySurveyController;

// Public API Endpoints — read-only + survey submission (throttled)
Route::middleware('throttle:30,1')->get('/guest-token', function() {
    $token = bin2hex(random_bytes(32));
    \Illuminate\Support\Facades\Cache::put('guest_token_' . $token, true, now()->addHours(24));
    return response()->json(['token' => $token, 'expires_in' => 86400]);
});

Route::middleware('throttle:60,1')->get('/search-gns', [\App\Http\Controllers\SearchController::class, 'searchGns']);

Route::middleware('throttle:120,1')->group(function () {
    Route::get('/category-data-tables', [\App\Http\Controllers\CategoryDataUploadController::class, 'getBulkDataCategories']);
    Route::get('/all-categories', [\App\Http\Controllers\CategoryDataUploadController::class, 'getAllCategories']);
    Route::get('/search-all-data', [\App\Http\Controllers\CategoryDataUploadController::class, 'searchAllData']);
    Route::get('/category-data/{slug}', [\App\Http\Controllers\CategoryDataUploadController::class, 'getData'])->middleware('keycloak.optional');
    Route::get('/category-tables/{slug}', [\App\Http\Controllers\CategoryTablesController::class, 'getTablesForCategory']);
    Route::post('/upload-survey-image', [\App\Http\Controllers\CategoryDataUploadController::class, 'uploadSurveyImage']);
    Route::get('/search-category-data/{slug}', [\App\Http\Controllers\CategoryDataUploadController::class, 'searchCategoryData']);

    // Public read: the survey form needs to load questions without auth
    Route::get('/business-survey-questions', [App\Http\Controllers\Api\BusinessSurveyQuestionController::class, 'index']);

    // Village progress is public: it is counts only, and it is what invites a
    // visitor to contribute in the first place.
    Route::get('/contributions/village/{ccode}', [\App\Http\Controllers\ContributionController::class, 'village']);
});

// Anyone may contribute village data; a signed-in contributor is credited.
Route::middleware(['throttle:30,1', 'keycloak.optional'])->group(function () {
    Route::post('/submit-survey-data/{slug}', [\App\Http\Controllers\CategoryDataUploadController::class, 'submitSurveyData']);
});

Route::middleware(['throttle:60,1', 'keycloak.admin'])->group(function () {
    Route::get('/contributions/mine', [\App\Http\Controllers\ContributionController::class, 'mine']);
    Route::get('/contributions/leaderboard', [\App\Http\Controllers\LeaderboardController::class, 'index']);
});

// Rapid fire rounds: signed-in only, because answers are attributed and deduped per person.
Route::middleware(['throttle:180,1', 'keycloak.admin'])->prefix('rapid-fire')->group(function () {
    Route::get('/decks', [\App\Http\Controllers\RapidFireController::class, 'decks']);
    Route::post('/sessions', [\App\Http\Controllers\RapidFireController::class, 'start']);
    Route::post('/sessions/{id}/answers', [\App\Http\Controllers\RapidFireController::class, 'answer']);
    Route::post('/sessions/{id}/complete', [\App\Http\Controllers\RapidFireController::class, 'complete']);
    Route::post('/sessions/{id}/counts', [\App\Http\Controllers\RapidFireController::class, 'counts']);
});

// Industry Survey submission — the page itself always requires a real Keycloak
// login before a user can reach the form (see IndustrySurveyPage.tsx's
// login-redirect effect), so every legitimate caller already carries a valid
// Bearer token. `keycloak.admin` (misleadingly named — it authenticates any
// verified token, admin or not) enforces that server-side too: previously
// these routes had no auth at all, and IndustrySurveyController read identity
// via `$request->user()`, which this custom guard never populates — so
// `user_id` was null on every row and the ownership check was a permanent
// no-op regardless of who called it. [2026-09-11 auth/IDOR fix]
Route::middleware(['throttle:20,1', 'keycloak.admin'])->group(function () {
    Route::post('/industry-survey', [IndustrySurveyController::class, 'store']);
    Route::post('/industry-survey/generate-reg-number', [IndustrySurveyController::class, 'generateRegNumber']);
    Route::get('/my-industry-surveys', [IndustrySurveyController::class, 'mySurveys']);
    Route::delete('/industry-survey/{id}', [IndustrySurveyController::class, 'destroy']);
});

// Research forms on the Resources & Research page (questionnaires published from the CEYSTEM form
// builder). Anyone may see the list; a fill link needs a verified sign-in (keycloak.admin verifies any
// user's token) and the controller refuses guest tokens.
Route::middleware(['throttle:60,1'])->get('/research-forms', [\App\Http\Controllers\ResearchFormsController::class, 'index']);
Route::middleware(['throttle:20,1', 'keycloak.admin'])->post('/research-forms/{form}/session', [\App\Http\Controllers\ResearchFormsController::class, 'session']);

// OTP routes stay outside the auth group: verifying phone ownership is a
// precondition of reaching a fully-authenticated state on some flows and must
// not itself require one. Both are still rate-limited, and OtpController adds
// a per-mobile send cooldown on top of the per-IP throttle below.
Route::middleware('throttle:20,1')->group(function () {
    Route::post('/otp/send', [\App\Http\Controllers\OtpController::class, 'send']);
    Route::post('/otp/verify', [\App\Http\Controllers\OtpController::class, 'verify']);
});


// Secure Locations API
Route::middleware(['keycloak.admin'])->get('/locations', function () {
    $file = storage_path('app/locations.json');
    if (!file_exists($file)) abort(404);
    return response()->file($file, ['Content-Type' => 'application/json', 'Cache-Control' => 'public, max-age=3600']);
});

Route::middleware(['keycloak.admin'])->group(function () {
    Route::get('/admin/rapid-fire-approvals', [\App\Http\Controllers\AdminRapidFireApprovalsController::class, 'index']);
    Route::post('/admin/rapid-fire-approvals/status', [\App\Http\Controllers\AdminRapidFireApprovalsController::class, 'updateStatus']);
});

// Province -> District -> DS -> GN mapping (managers; role checked in the controller)
Route::middleware(['throttle:240,1,admin-gn-mapping', 'keycloak.admin'])->prefix('admin/gn-mapping')->group(function () {
    Route::get('/', [\App\Http\Controllers\AdminGnMappingController::class, 'index']);
    Route::get('/options', [\App\Http\Controllers\AdminGnMappingController::class, 'options']);
});

// Protected API Endpoints (Super Admin Only)
Route::middleware(['keycloak.admin', 'super_admin'])->group(function () {

    Route::get('/admin/workspace', [\App\Http\Controllers\AdminWorkspaceController::class, 'index']);
    Route::prefix('admin/location-api')->middleware('throttle:30,1,admin-location-api')->group(function () {
        Route::get('/keys', [\App\Http\Controllers\AdminLocationApiController::class, 'index']);
        Route::post('/keys', [\App\Http\Controllers\AdminLocationApiController::class, 'store']);
        Route::post('/keys/{id}/revoke', [\App\Http\Controllers\AdminLocationApiController::class, 'revoke']);
        Route::patch('/keys/{id}/expiry', [\App\Http\Controllers\AdminLocationApiController::class, 'updateExpiry']);
        Route::get('/preview', [\App\Http\Controllers\AdminLocationApiController::class, 'preview']);
    });
    Route::prefix('admin/administrations')->middleware('throttle:240,1,admin-administrations')->group(function () {
        Route::get('/', [\App\Http\Controllers\AdminAdministrationController::class, 'index']);
        Route::get('/filters', [\App\Http\Controllers\AdminAdministrationController::class, 'filters']);
        Route::get('/export', [\App\Http\Controllers\AdminAdministrationController::class, 'export']);
        Route::get('/categories', [\App\Http\Controllers\AdminAdministrationController::class, 'categories']);
        Route::get('/categories/{id}/delete-impact', [\App\Http\Controllers\AdminAdministrationController::class, 'categoryDeleteImpact']);
        Route::post('/', [\App\Http\Controllers\AdminAdministrationController::class, 'store']);
        Route::post('/bulk-delete', [\App\Http\Controllers\AdminAdministrationController::class, 'bulkDelete']);
        Route::post('/bulk-status', [\App\Http\Controllers\AdminAdministrationController::class, 'bulkStatus']);
        Route::put('/{id}', [\App\Http\Controllers\AdminAdministrationController::class, 'update']);
        Route::delete('/{id}', [\App\Http\Controllers\AdminAdministrationController::class, 'destroy']);
    });

    Route::get('/industry-surveys', [IndustrySurveyController::class, 'index']);
    Route::patch('/industry-surveys/{id}/approve', [IndustrySurveyController::class, 'approve']);

    Route::get('/user-submissions', [\App\Http\Controllers\CategoryDataUploadController::class, 'getUserSubmissions']);

    Route::post('/upload-category-image', [ImageUploadController::class, 'upload']);
    Route::post('/upload-category-data', [\App\Http\Controllers\CategoryDataUploadController::class, 'upload']);
    Route::put('/category-data/{slug}/{id}', [\App\Http\Controllers\CategoryDataUploadController::class, 'updateData']);
    Route::delete('/category-data/{slug}/{id}', [\App\Http\Controllers\CategoryDataUploadController::class, 'deleteData']);
    Route::post('/category-data/{slug}/bulk-delete', [\App\Http\Controllers\CategoryDataUploadController::class, 'bulkDeleteData']);
    Route::post('/category-data/{slug}/clear-all', [\App\Http\Controllers\CategoryDataUploadController::class, 'clearAllData']);
    Route::post('/category-data/{slug}/{id}/image', [\App\Http\Controllers\CategoryDataUploadController::class, 'uploadImage']);
    Route::post('/category-data/{slug}/{id}/approve', [\App\Http\Controllers\CategoryDataUploadController::class, 'approveData']);
    Route::post('/category-data/{slug}/{id}/replace', [\App\Http\Controllers\CategoryDataUploadController::class, 'replaceData']);
    Route::post('/category-data/{slug}/generate-all-reg-numbers', [\App\Http\Controllers\CategoryDataUploadController::class, 'generateAllRegNumbers']);
    Route::post('/category-data/{slug}/{id}/generate-reg-number', [\App\Http\Controllers\CategoryDataUploadController::class, 'generateRegNumber']);

    // [C-01 FIX] Business Survey Questions write operations — super_admin only
    // `all` differs from the public GET by including inactive rows, which the
    // builder needs in order to show and re-enable a deactivated question.
    Route::get('/business-survey-questions/all', [App\Http\Controllers\Api\BusinessSurveyQuestionController::class, 'adminIndex']);
    Route::post('/business-survey-questions', [App\Http\Controllers\Api\BusinessSurveyQuestionController::class, 'store']);
    Route::put('/business-survey-questions/{id}', [App\Http\Controllers\Api\BusinessSurveyQuestionController::class, 'update']);
    Route::delete('/business-survey-questions/{id}', [App\Http\Controllers\Api\BusinessSurveyQuestionController::class, 'destroy']);
});


// Serve images through PHP since frontend Nginx container doesn't share the volume
Route::get('/uploads/{path}', function($path) {
    $root = realpath(public_path('uploads'));
    $file = $root === false ? false : realpath($root . DIRECTORY_SEPARATOR . $path);
    if ($file !== false && str_starts_with($file, $root . DIRECTORY_SEPARATOR) && is_file($file)) {
        return response()->file($file);
    }
    abort(404);
})->where('path', '.*');

// ─── Public Business Profile Routes (No Auth) ───────────────────────────────
use App\Http\Controllers\PublicBusinessController;

Route::middleware('throttle:120,1')->group(function () {
    Route::get('/public/business/{regNumber}', [PublicBusinessController::class, 'show'])
        ->where('regNumber', '.*');
    Route::get('/public/surveys-by-ccode/{ccode}', [PublicBusinessController::class, 'byCcode']);
    Route::get('/public/business/{regNumber}/qr-image', [PublicBusinessController::class, 'qrImage'])
        ->where('regNumber', '.*');
});

Route::middleware('throttle:10,1')->group(function () {
    Route::post('/public/qr-otp/send', [PublicBusinessController::class, 'sendQrOtp']);
    Route::post('/public/qr-otp/verify', [PublicBusinessController::class, 'verifyQrOtp']);
});
