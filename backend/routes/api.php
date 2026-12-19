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
Route::middleware('throttle:30,1,guest-token')->get('/guest-token', function() {
    $token = bin2hex(random_bytes(32));
    \Illuminate\Support\Facades\Cache::put('guest_token_' . $token, true, now()->addHours(24));
    return response()->json(['token' => $token, 'expires_in' => 86400]);
});

Route::middleware('throttle:60,1,search-gns')->get('/search-gns', [\App\Http\Controllers\SearchController::class, 'searchGns']);

Route::middleware('throttle:120,1,public-read')->group(function () {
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
Route::middleware(['throttle:30,1,submit-survey', 'keycloak.optional'])->group(function () {
    Route::post('/submit-survey-data/{slug}', [\App\Http\Controllers\CategoryDataUploadController::class, 'submitSurveyData']);
});

Route::middleware(['throttle:60,1,contributions-mine', 'keycloak.admin'])->group(function () {
    Route::get('/contributions/mine', [\App\Http\Controllers\ContributionController::class, 'mine']);
    Route::get('/contributions/leaderboard', [\App\Http\Controllers\LeaderboardController::class, 'index']);
});

// Rapid fire rounds: signed-in only, because answers are attributed and deduped per person.
Route::middleware(['throttle:180,1,rapid-fire', 'keycloak.admin'])->prefix('rapid-fire')->group(function () {
    Route::get('/decks', [\App\Http\Controllers\RapidFireController::class, 'decks']);
    Route::post('/sessions', [\App\Http\Controllers\RapidFireController::class, 'start']);
    Route::post('/sessions/{id}/answers', [\App\Http\Controllers\RapidFireController::class, 'answer']);
    Route::post('/sessions/{id}/complete', [\App\Http\Controllers\RapidFireController::class, 'complete']);
    Route::post('/sessions/{id}/counts', [\App\Http\Controllers\RapidFireController::class, 'counts']);
    Route::post('/items/{ceycode}/answer', [\App\Http\Controllers\RapidFireController::class, 'answerItem']);
    // Yes / No / Not sure on the cards of a village category page (VillageTopicController)
    Route::get('/topics/mine', [\App\Http\Controllers\VillageTopicController::class, 'mine']);
    Route::get('/topics/cards/{ccode}/{slug}', [\App\Http\Controllers\VillageTopicController::class, 'cardsSignedIn']);
    Route::post('/topics/{id}/answer', [\App\Http\Controllers\VillageTopicController::class, 'answer'])->whereNumber('id');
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
Route::middleware(['throttle:20,1,industry-survey', 'keycloak.admin'])->group(function () {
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
Route::middleware('throttle:20,1,otp')->group(function () {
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


// ─── CEYSTEM National Development Intelligence (docs/ceystem-ndi-integration-plan.md) ───
// Not under /api/v1: that prefix is the partner Location API behind API keys.
// Authorisation beyond sign-in is per record and per area in App\Services\Ndi\NdiAccess.
Route::get('/ndi/health', [\App\Http\Controllers\Ndi\NdiSystemController::class, 'health'])->middleware('throttle:60,1,ndi-health');
Route::prefix('ndi')->middleware([\App\Http\Middleware\RecordNdiMetrics::class, \App\Http\Middleware\TranslateNdiMessages::class, 'throttle:240,1,ndi', 'keycloak.admin', 'ndi.db-scope'])->group(function () {
    $ref = \App\Http\Controllers\Ndi\NdiReferenceController::class;
    $analytics = \App\Http\Controllers\Ndi\NdiAnalyticsController::class;
    $obs = \App\Http\Controllers\Ndi\NdiObservationController::class;
    $map = \App\Http\Controllers\Ndi\NdiMappingController::class;
    $admin = \App\Http\Controllers\Ndi\NdiAdminController::class;
    $plan = \App\Http\Controllers\Ndi\NdiPlanningController::class;

    $sys = \App\Http\Controllers\Ndi\NdiSystemController::class;

    Route::get('/me', [$ref, 'me']);
    Route::get('/config', [$sys, 'config']);
    Route::put('/admin/settings', [$sys, 'updateSettings']);
    Route::get('/admin/system', [$sys, 'system']);
    Route::get('/admin/roles', [$sys, 'roles']);
    Route::post('/admin/roles', [$sys, 'saveRole']);
    Route::put('/admin/roles/{code}', [$sys, 'saveRole'])->where('code', '[a-z_]+');
    Route::get('/frameworks', [$ref, 'frameworks']);
    Route::get('/frameworks/sdg/{goal}/targets', [$ref, 'sdgTargets'])->whereNumber('goal');
    Route::get('/geo', [$ref, 'geo']);
    Route::get('/geo/search', [$ref, 'geoSearch']);
    Route::get('/factors', [$ref, 'factors']);
    Route::get('/factors/{ceycode}', [$ref, 'factor']);
    Route::get('/factors/{ceycode}/quality', [$ref, 'factorQuality']);
    Route::post('/factors/{ceycode}/aliases', [$ref, 'addAlias'])->middleware('throttle:60,1,ndi-write');
    Route::delete('/factor-aliases/{id}', [$ref, 'removeAlias'])->whereNumber('id');
    Route::get('/factors/{ceycode}/components', [$map, 'components']);
    $card = \App\Http\Controllers\Ndi\NdiCardController::class;
    Route::get('/data-cards', [$card, 'index']);
    Route::get('/data-cards/{ceycode}', [$card, 'show']);
    Route::get('/data-cards/{ceycode}/legal', [$card, 'legal']);
    Route::get('/data-cards/{ceycode}/evidence', [$card, 'evidence']);
    Route::post('/data-cards/{ceycode}/media', [$card, 'addImage'])->middleware('throttle:30,1,ndi-write');
    Route::get('/media', [$card, 'pictures']);
    Route::post('/media/review', [$card, 'reviewImages']);
    Route::post('/media/{id}/primary', [$card, 'makePrimary'])->whereNumber('id');
    Route::get('/components', fn () => response()->json(['components' => \App\Services\Ndi\ComponentLinks::COMPONENTS]));

    $area = \App\Http\Controllers\Ndi\NdiAreaController::class;
    Route::get('/area/{level}/{code}', [$area, 'show'])->whereIn('level', ['national', 'province', 'district', 'ds', 'gn']);
    Route::get('/village/{gn}', [$area, 'village']);
    Route::get('/village/{code}/summary', [$area, 'villageSummary']);
    Route::get('/area-status', [$area, 'status']);

    Route::get('/analytics/overview', [$analytics, 'overview']);
    Route::get('/indicators', [$analytics, 'indicators']);
    Route::get('/analytics/indicators/{id}', [$analytics, 'indicator'])->whereNumber('id');
    Route::get('/analytics/frameworks/{type}/{id}', [$analytics, 'framework'])->whereNumber('id');

    Route::get('/observations', [$obs, 'index']);
    Route::get('/observations/{id}', [$obs, 'show'])->whereNumber('id');
    Route::get('/profile', [$obs, 'profile']);
    $evidence = \App\Http\Controllers\Ndi\NdiEvidenceController::class;
    Route::get('/evidence', [$evidence, 'index']);
    Route::get('/evidence/{id}', [$evidence, 'download'])->whereNumber('id');
    Route::post('/evidence', [$evidence, 'store'])->middleware('throttle:60,1,ndi-write');
    Route::post('/evidence/{id}/verify', [$evidence, 'verify'])->whereNumber('id');
    Route::middleware('throttle:60,1,ndi-write')->group(function () use ($obs) {
        Route::post('/observations', [$obs, 'store']);
        Route::post('/observations/batch', [$obs, 'storeBatch']);
        Route::post('/observations/{id}/verify', [$obs, 'verify'])->whereNumber('id');
    });

    $item = \App\Http\Controllers\Ndi\NdiItemController::class;
    Route::get('/items/{ceycode}/gn/{gn}', [$item, 'show']);
    Route::get('/items/{ceycode}/gn/{gn}/fields/{field}', [$item, 'history']);
    Route::get('/item-facts/queue', [$item, 'queue']);
    Route::middleware('throttle:60,1,ndi-write')->group(function () use ($item) {
        Route::post('/items/{ceycode}/gn/{gn}/facts', [$item, 'store']);
        Route::post('/item-facts/{id}/verify', [$item, 'verify'])->whereNumber('id');
    });

    $kb = \App\Http\Controllers\Ndi\NdiKnowledgeController::class;
    Route::get('/factors/{ceycode}/knowledge', [$kb, 'factor']);
    Route::post('/kb/records/{id}/review', [$kb, 'review'])->whereNumber('id')->middleware('throttle:120,1,ndi-write');
    Route::get('/factors/{ceycode}/profile', [$kb, 'profile']);
    Route::post('/kb/profiles/{id}/review', [$kb, 'reviewProfile'])->whereNumber('id')->middleware('throttle:120,1,ndi-write');
    Route::get('/mappings', [$map, 'index']);
    Route::get('/mappings/suggest', [$map, 'suggest'])->middleware('throttle:60,1,ndi-suggest');
    Route::post('/mappings/suggest-ai', [$map, 'suggestAi'])->middleware('throttle:10,1,ndi-suggest-ai');
    Route::get('/mappings/suggest-components', [$map, 'suggestComponents'])->middleware('throttle:60,1,ndi-suggest');
    Route::post('/mappings/suggest-components-ai', [$map, 'suggestComponentsAi'])->middleware('throttle:10,1,ndi-suggest-ai');
    Route::post('/mappings', [$map, 'store']);
    Route::post('/mappings/review', [$map, 'review']);
    Route::post('/mappings/{id}/retire', [$map, 'retire'])->whereNumber('id');

    Route::get('/projects', [$plan, 'projects']);
    Route::get('/projects/portfolio', [$plan, 'portfolio']);
    Route::get('/projects/{id}', [$plan, 'project'])->whereNumber('id');
    Route::post('/projects', [$plan, 'saveProject']);
    Route::put('/projects/{id}', [$plan, 'saveProject'])->whereNumber('id');
    Route::get('/cdcs', [$plan, 'cdcs']);
    Route::get('/cdcs/{id}', [$plan, 'cdc'])->whereNumber('id');
    Route::post('/cdcs', [$plan, 'storeCdc']);
    Route::post('/cdcs/{id}/members', [$plan, 'storeCdcMember'])->whereNumber('id');
    Route::patch('/cdc-members/{id}', [$plan, 'updateCdcMember'])->whereNumber('id');
    Route::post('/cdcs/{id}/meetings', [$plan, 'storeCdcMeeting'])->whereNumber('id');
    Route::put('/cdc-meetings/{id}', [$plan, 'updateCdcMeeting'])->whereNumber('id');
    // Nominations and complaints (guideline PS/DAD/PSS/01/25/G, clauses 7 and 19); anybody signed in may send them
    $council = \App\Http\Controllers\Ndi\NdiCouncilController::class;
    Route::post('/cdcs/{id}/nominations', [$council, 'nominate'])->whereNumber('id')->middleware('throttle:10,60,ndi-nominations');
    Route::post('/cdc-nominations/{id}/recommend', [$council, 'recommend'])->whereNumber('id');
    Route::post('/cdc-nominations/{id}/decide', [$council, 'decide'])->whereNumber('id');
    Route::post('/cdcs/{id}/complaints', [$council, 'complain'])->whereNumber('id')->middleware('throttle:5,60,ndi-complaints');
    Route::post('/cdc-complaints/{id}/handle', [$council, 'handleComplaint'])->whereNumber('id');

    // Projects: implementation records (activities, funding, expenditure) and social audits
    Route::post('/projects/{id}/activities', [$plan, 'saveActivity'])->whereNumber('id');
    Route::put('/projects/{id}/activities/{activity}', [$plan, 'saveActivity'])->whereNumber(['id', 'activity']);
    Route::post('/projects/{id}/funding', [$plan, 'saveFunding'])->whereNumber('id');
    Route::put('/projects/{id}/funding/{funding}', [$plan, 'saveFunding'])->whereNumber(['id', 'funding']);
    Route::post('/projects/{id}/expenditures', [$plan, 'storeExpenditure'])->whereNumber('id');
    Route::post('/projects/{id}/reports', [$plan, 'storeReport'])->whereNumber('id');
    Route::post('/project-reports/{id}/review', [$plan, 'reviewReport'])->whereNumber('id');
    Route::post('/social-audits', [$plan, 'storeAudit']);
    Route::post('/social-audits/{id}/close', [$plan, 'closeAudit'])->whereNumber('id');
    // CDC governance: subcommittees, decisions, proposals
    Route::post('/cdcs/{id}/subcommittees', [$plan, 'storeSubcommittee'])->whereNumber('id');
    Route::post('/cdc-subcommittees/{id}/verify', [$plan, 'verifySubcommittee'])->whereNumber('id');
    Route::post('/cdc-meetings/{id}/decisions', [$plan, 'storeDecision'])->whereNumber('id');
    Route::patch('/cdc-decisions/{id}', [$plan, 'updateDecision'])->whereNumber('id');
    Route::post('/cdcs/{id}/proposals', [$plan, 'storeProposal'])->whereNumber('id');
    Route::post('/cdc-proposals/{id}/decide', [$plan, 'decideProposal'])->whereNumber('id');

    // Village Development Plans 2027–2031
    $vdp = \App\Http\Controllers\Ndi\NdiVdpController::class;
    Route::get('/plans', [$vdp, 'index']);
    Route::get('/plans/{id}', [$vdp, 'show'])->whereNumber('id');
    Route::get('/plans/{id}/steps', [$vdp, 'steps'])->whereNumber('id');
    Route::get('/plans/{id}/versions/{version}', [$vdp, 'version'])->whereNumber(['id', 'version']);
    Route::get('/plans/{id}/baseline', [$vdp, 'baseline'])->whereNumber('id');
    Route::post('/plans', [$vdp, 'store']);
    Route::put('/plans/{id}', [$vdp, 'update'])->whereNumber('id');
    Route::post('/plans/{id}/status', [$vdp, 'transition'])->whereNumber('id');
    Route::post('/plans/{id}/reports', [$vdp, 'storeReport'])->whereNumber('id');
    Route::put('/plans/{id}/capitals/{capital}', [$vdp, 'saveCapital'])->whereNumber(['id', 'capital']);
    Route::post('/plans/{id}/issues', [$vdp, 'saveIssue'])->whereNumber('id');
    Route::put('/plans/{id}/issues/{issue}', [$vdp, 'saveIssue'])->whereNumber(['id', 'issue']);
    Route::post('/plans/{id}/objectives', [$vdp, 'saveObjective'])->whereNumber('id');
    Route::put('/plans/{id}/objectives/{objective}', [$vdp, 'saveObjective'])->whereNumber(['id', 'objective']);
    Route::delete('/plan-items/{kind}/{item}', [$vdp, 'deleteItem'])->whereIn('kind', ['issues', 'objectives'])->whereNumber('item');

    // Work breakdown of councils and village plans, and the tasks given out for it
    $work = \App\Http\Controllers\Ndi\NdiWorkController::class;
    Route::get('/work-items', [$work, 'items']);
    Route::get('/tasks', [$work, 'index']);
    Route::get('/tasks/people', [$work, 'people']);
    Route::get('/tasks/export', [$work, 'export']);
    Route::get('/tasks/{id}', [$work, 'show'])->whereNumber('id');
    Route::post('/tasks', [$work, 'store']);
    Route::put('/tasks/{id}', [$work, 'update'])->whereNumber('id');
    Route::post('/tasks/{id}/progress', [$work, 'progress'])->whereNumber('id');

    // Village Resource Profile workflow, resource register, risk profile, community validation
    $res = \App\Http\Controllers\Ndi\NdiResourceController::class;
    Route::get('/profiles', [$res, 'profiles']);
    Route::post('/profiles', [$res, 'openProfile']);
    Route::post('/profiles/{id}/submit', [$res, 'submitProfile'])->whereNumber('id');
    Route::post('/profiles/{id}/review', [$res, 'reviewProfile'])->whereNumber('id');
    Route::get('/assets', [$res, 'assets']);
    Route::post('/assets', [$res, 'saveAsset']);
    Route::put('/assets/{id}', [$res, 'saveAsset'])->whereNumber('id');
    Route::get('/risks', [$res, 'risks']);
    Route::post('/risks', [$res, 'saveRisk']);
    Route::put('/risks/{id}', [$res, 'saveRisk'])->whereNumber('id');
    Route::get('/community-organizations', [$res, 'communityOrganizations']);
    Route::post('/community-organizations', [$res, 'saveCommunityOrganization']);
    Route::put('/community-organizations/{id}', [$res, 'saveCommunityOrganization'])->whereNumber('id');
    Route::get('/register/{kind}/{id}', [$res, 'record'])->whereIn('kind', ['asset', 'risk', 'organization'])->whereNumber('id');
    Route::post('/register/{kind}/{id}/verify', [$res, 'verifyRecord'])->whereIn('kind', ['asset', 'risk', 'organization'])->whereNumber('id');
    Route::post('/register/{kind}/{id}/retire', [$res, 'retireRecord'])->whereIn('kind', ['asset', 'risk', 'organization'])->whereNumber('id');
    Route::get('/feedback', [$res, 'feedback']);
    Route::post('/feedback', [$res, 'storeFeedback'])->middleware('throttle:20,1,ndi-feedback');
    Route::post('/feedback/{id}/resolve', [$res, 'resolveFeedback'])->whereNumber('id');

    // Government portal, requests, coordination, SDG monitoring, sources, quality flags
    $gov = \App\Http\Controllers\Ndi\NdiGovernanceController::class;
    Route::get('/portal', [$gov, 'portal']);
    Route::get('/organizations', [$gov, 'organizations']);
    Route::get('/requests', [$gov, 'requests']);
    Route::post('/requests', [$gov, 'storeRequest']);
    Route::post('/requests/{id}/respond', [$gov, 'respondRequest'])->whereNumber('id');
    Route::get('/coordination-bodies', [$gov, 'bodies']);
    Route::post('/coordination-bodies', [$gov, 'saveBody']);
    Route::put('/coordination-bodies/{id}', [$gov, 'saveBody'])->whereNumber('id');
    Route::get('/governance-documents', [$gov, 'documents']);
    Route::post('/governance-documents', [$gov, 'saveDocument']);
    Route::put('/governance-documents/{id}', [$gov, 'saveDocument'])->whereNumber('id');
    Route::post('/governance-documents/{document}/provisions', [$gov, 'saveProvision'])->whereNumber('document');
    Route::put('/governance-documents/{document}/provisions/{id}', [$gov, 'saveProvision'])->whereNumber(['document', 'id']);
    Route::get('/cdc-roles', [$gov, 'cdcRoles']);
    Route::post('/cdc-roles', [$gov, 'saveCdcRole']);
    Route::put('/cdc-roles/{id}', [$gov, 'saveCdcRole'])->whereNumber('id');
    Route::get('/sdg/indicators', [$gov, 'sdgIndicators']);
    Route::post('/sdg/indicators', [$gov, 'saveSdgIndicator']);
    Route::put('/sdg/indicators/{id}', [$gov, 'saveSdgIndicator'])->whereNumber('id');
    Route::get('/sdg/monitoring', [$gov, 'sdgMonitoring']);
    Route::post('/sdg/monitoring', [$gov, 'saveSdgMonitoring']);
    Route::put('/sdg/monitoring/{id}', [$gov, 'saveSdgMonitoring'])->whereNumber('id');
    Route::post('/sdg/monitoring/{id}/observations', [$gov, 'storeSdgObservation'])->whereNumber('id');
    Route::get('/sources', [$gov, 'sources']);
    Route::post('/sources', [$gov, 'saveSource']);
    Route::put('/sources/{id}', [$gov, 'saveSource'])->whereNumber('id');
    Route::get('/quality-flags', [$gov, 'flags']);
    Route::post('/quality-flags/{id}/review', [$gov, 'reviewFlag'])->whereNumber('id');

    // Trend and risk findings, reviewed by a person (Proposal §16)
    $insight = \App\Http\Controllers\Ndi\NdiInsightController::class;
    Route::get('/insights', [$insight, 'index']);
    Route::get('/signals', [$insight, 'signals']);
    Route::post('/insights/{id}/review', [$insight, 'review'])->whereNumber('id');
    Route::post('/insights/scan', [$insight, 'scan'])->middleware('throttle:6,1,ndi-scan');

    // Answers from a spreadsheet
    $import = \App\Http\Controllers\Ndi\NdiImportController::class;
    Route::get('/imports', [$import, 'index']);
    Route::get('/imports/template', [$import, 'template'])->middleware('throttle:20,1,ndi-export');
    Route::post('/imports', [$import, 'store'])->middleware('throttle:10,1,ndi-import');

    // Items missing from the Administration master: proposed and reviewed here, added by the master's own maintainers
    $items = \App\Http\Controllers\Ndi\NdiClassificationController::class;
    Route::get('/classification-proposals', [$items, 'index']);
    Route::get('/classification-proposals/export', [$items, 'export'])->middleware('throttle:10,1,ndi-export');
    Route::post('/classification-proposals', [$items, 'save']);
    Route::put('/classification-proposals/{id}', [$items, 'save'])->whereNumber('id');
    Route::post('/classification-proposals/{id}/review', [$items, 'review'])->whereNumber('id');
    Route::post('/classification-proposals/{id}/added', [$items, 'added'])->whereNumber('id');

    // Map layers
    $mapLayers = \App\Http\Controllers\Ndi\NdiMapController::class;
    Route::get('/map/shapes', [$mapLayers, 'shapes']);
    Route::get('/map/points', [$mapLayers, 'points']);
    Route::get('/map/locate', [$mapLayers, 'locate']);
    Route::get('/map/nearest', [$mapLayers, 'nearest']);
    Route::get('/map/land', [$mapLayers, 'land']);

    // Reports and exports (exports are permission-checked and audited)
    $rep = \App\Http\Controllers\Ndi\NdiReportController::class;
    Route::get('/reports/village', [$rep, 'village']);
    Route::get('/reports/build/{kind}', [$rep, 'build'])->whereIn('kind', ['village', 'factor', 'capital', 'pillar', 'sdg', 'organization', 'quality', 'plan'])->middleware('throttle:60,1,ndi-report');
    Route::get('/reports/coverage', [$rep, 'coverage']);
    Route::get('/reports/quality', [$rep, 'quality']);
    Route::post('/boundary-decisions', [$rep, 'decideBoundary'])->middleware('throttle:20,1,ndi-boundaries');
    Route::delete('/boundary-decisions/{a}/{b}', [$rep, 'undoBoundary'])->where(['a' => 'LK[0-9]+', 'b' => 'LK[0-9]+'])->middleware('throttle:20,1,ndi-boundaries');
    Route::get('/reports/integrity', [$rep, 'integrity']);
    Route::get('/reports/kpis', [$rep, 'kpis']);
    Route::get('/reports/custom', [$rep, 'custom'])->middleware('throttle:30,1,ndi-export');
    Route::get('/exports/observations', [$rep, 'exportObservations'])->middleware('throttle:10,1,ndi-export');
    Route::get('/exports/frameworks/{type}/{id}', [$rep, 'exportFramework'])->whereNumber('id')->middleware('throttle:10,1,ndi-export');

    // Programme decisions: calculation rules, pilot areas, targets of the success measures, data-sharing agreements
    $programme = \App\Http\Controllers\Ndi\NdiProgrammeController::class;
    Route::get('/aggregation-rules', [$programme, 'rules']);
    Route::get('/pilot-areas', [$programme, 'pilotAreas']);
    Route::get('/agreements', [$programme, 'agreements']);
    Route::middleware('throttle:60,1,ndi-write')->group(function () use ($programme) {
        Route::post('/admin/aggregation-rules/approve', [$programme, 'approveRules']);
        Route::post('/admin/pilot-areas', [$programme, 'storePilotArea']);
        Route::post('/admin/pilot-areas/{id}/end', [$programme, 'endPilotArea'])->whereNumber('id');
        Route::post('/admin/measures/baselines', [$programme, 'recordBaselines']);
        Route::put('/admin/measures/{scope}/{measure}', [$programme, 'saveTarget'])->where(['scope' => '[a-z]+', 'measure' => '[a-z_]+']);
        Route::post('/admin/agreements', [$programme, 'saveAgreement']);
        Route::put('/admin/agreements/{id}', [$programme, 'saveAgreement'])->whereNumber('id');
    });

    // Helpdesk
    $help = \App\Http\Controllers\Ndi\NdiSupportController::class;
    Route::get('/support', [$help, 'index']);
    Route::get('/support/{id}', [$help, 'show'])->whereNumber('id');
    Route::post('/support', [$help, 'store'])->middleware('throttle:10,60,ndi-support');
    Route::post('/support/{id}/replies', [$help, 'reply'])->whereNumber('id')->middleware('throttle:60,1,ndi-write');
    Route::post('/support/{id}/close', [$help, 'close'])->whereNumber('id')->middleware('throttle:60,1,ndi-write');

    Route::get('/categories', [$admin, 'categories']);
    Route::post('/admin/indicators', [$admin, 'storeIndicator']);
    Route::put('/admin/indicators/{id}', [$admin, 'updateIndicator'])->whereNumber('id');
    Route::put('/admin/frameworks/{type}/{id}', [$admin, 'updateFramework'])->whereNumber('id');
    Route::get('/admin/organizations', [$admin, 'organizations']);
    Route::post('/admin/organizations', [$admin, 'storeOrganization']);
    Route::put('/admin/organizations/{id}', [$admin, 'updateOrganization'])->whereNumber('id');
    Route::post('/admin/organizations/{id}/members', [$admin, 'storeMember'])->whereNumber('id');
    Route::put('/admin/members/{id}', [$admin, 'updateMember'])->whereNumber('id');
    Route::post('/admin/organizations/{id}/scopes', [$admin, 'storeScope'])->whereNumber('id');
    Route::post('/admin/scopes/{id}/end', [$admin, 'endScope'])->whereNumber('id');
    Route::get('/admin/audit', [$admin, 'audit']);
    Route::post('/admin/admin-refs/sync', [$admin, 'syncAdminRefs'])->middleware('throttle:6,1,ndi-sync');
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

Route::middleware('throttle:120,1,public-business')->group(function () {
    Route::get('/public/business/{regNumber}', [PublicBusinessController::class, 'show'])
        ->where('regNumber', '.*');
    Route::get('/public/surveys-by-ccode/{ccode}', [PublicBusinessController::class, 'byCcode']);
    // Village profile for the public /gnpage: steward-accepted only (NdiKnowledgeController::publicProfile).
    Route::get('/public/village-names/{ccode}', [\App\Http\Controllers\VillageTopicController::class, 'names']);
    Route::get('/public/village-topics/{ccode}/{slug}', [\App\Http\Controllers\VillageTopicController::class, 'index']);
    Route::get('/public/item-profiles/{ceycode}', [\App\Http\Controllers\Ndi\NdiKnowledgeController::class, 'publicProfile']);
    Route::get('/public/business/{regNumber}/qr-image', [PublicBusinessController::class, 'qrImage'])
        ->where('regNumber', '.*');
});

Route::middleware('throttle:10,1,qr-otp')->group(function () {
    Route::post('/public/qr-otp/send', [PublicBusinessController::class, 'sendQrOtp']);
    Route::post('/public/qr-otp/verify', [PublicBusinessController::class, 'verifyQrOtp']);
});
