<?php

namespace App\Http\Middleware;

use App\Services\Ndi\Labels;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Puts the reasons the server gives for refusing something into the reader's language (Accept-Language, as the screens send it). */
class TranslateNdiMessages
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $language = substr((string) $request->header('Accept-Language'), 0, 2);
        if (!$response instanceof JsonResponse || !in_array($language, ['en', 'si', 'ta'], true)) return $response;
        // Objects stay objects: an empty one must not come back as a list.
        $data = json_decode($response->getContent());
        if (!is_object($data)) return $response;
        // A successful answer may hold people's own text; there, only the list of refused rows is the server's.
        // In English only the notes under the fields are reworded; the summary keeps naming the field.
        foreach ($response->isSuccessful() || $language === 'en' ? ['errors'] : ['message', 'error', 'errors'] as $key) {
            if (isset($data->$key)) $data->$key = $this->translated($data->$key, $language);
        }
        return $response->setContent(json_encode($data, $response->getEncodingOptions()));
    }

    private function translated(mixed $value, string $language): mixed
    {
        if (is_string($value)) return Labels::message($value, $language);
        if (is_array($value)) return array_map(fn ($v) => $this->translated($v, $language), $value);
        if (is_object($value)) foreach ($value as $k => $v) if (!in_array($k, ['column', 'row'], true)) $value->$k = $this->translated($v, $language);
        return $value;
    }
}
