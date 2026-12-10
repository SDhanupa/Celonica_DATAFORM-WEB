<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Research forms on the Resources & Research page: questionnaires an administrator published in the
 * CEYSTEM form builder (app.ceylonica.org). This server talks to the form builder with a key
 * (FORM_BUILDER_API_KEY) that never reaches the browser. The list is public; a fill link is made only
 * for a signed-in user, and the form builder saves the answers with that user and GN page.
 */
class ResearchFormsController extends Controller
{
    private function client()
    {
        return Http::baseUrl(rtrim((string) config('services.form_builder.url'), '/'))
            ->withHeaders(['X-Ceystem-Key' => (string) config('services.form_builder.key'), 'Accept' => 'application/json'])
            ->timeout(15);
    }

    private function configured(): bool
    {
        return config('services.form_builder.url') && config('services.form_builder.key');
    }

    public function index(): JsonResponse
    {
        if (!$this->configured()) return response()->json(['data' => []]);
        try {
            $forms = Cache::remember('research_forms', 60, function () {
                $r = $this->client()->get('/ceystem/forms');
                if (!$r->successful()) throw new \RuntimeException('form builder returned ' . $r->status());
                return (array) ($r->json('data') ?? []);
            });
            return response()->json(['data' => $forms]);
        } catch (\Throwable $e) {
            Log::warning('[ResearchForms] list failed: ' . $e->getMessage());
            return response()->json(['data' => [], 'error' => 'Research forms are not available right now.'], 503);
        }
    }

    public function session(Request $request, string $form): JsonResponse
    {
        // Identity comes only from the verified token (request attributes), never from the body.
        $sub = $request->attributes->get('keycloak_sub');
        if (!is_string($sub) || $sub === '') return response()->json(['error' => 'Please sign in to fill this form.'], 401);
        if (!preg_match('/^[A-Za-z0-9_-]{1,64}$/', $form)) return response()->json(['error' => 'Unknown form.'], 404);
        if (!$this->configured()) return response()->json(['error' => 'Research forms are not set up.'], 503);

        $user = $request->attributes->get('current_user');
        $name = trim(implode(' ', array_filter([
            $request->attributes->get('keycloak_first_name') ?? ($user->first_name ?? null),
            $request->attributes->get('keycloak_last_name') ?? ($user->last_name ?? null),
        ])));
        $gnCode = mb_substr(trim((string) $request->input('gn_code', '')), 0, 32);
        $gnName = mb_substr(trim((string) $request->input('gn_name', '')), 0, 160);
        // Verified by ceystem.com's sign-in; the form builder records answers under this address.
        $email = $request->attributes->get('keycloak_email') ?? ($user->email ?? null);
        $email = is_string($email) && filter_var($email, FILTER_VALIDATE_EMAIL) ? strtolower($email) : null;

        try {
            $r = $this->client()->post("/ceystem/forms/{$form}/session", [
                'user_sub' => $sub, 'user_name' => $name ?: null, 'user_email' => $email, 'gn_code' => $gnCode ?: null, 'gn_name' => $gnName ?: null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('[ResearchForms] session failed: ' . $e->getMessage());
            return response()->json(['error' => 'The form could not be opened right now.'], 503);
        }
        if ($r->status() === 404) return response()->json(['error' => 'This form is no longer published.'], 404);
        if (!$r->successful()) return response()->json(['error' => 'The form could not be opened right now.'], 502);
        return response()->json($r->json());
    }
}
