<?php

declare(strict_types=1);

namespace App\Core\Http;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * An RFC 9457 problem response (spec/05 section 1.4): type, title, status, detail, instance,
 * plus our extensions (`code`, `errors` on 422 only, ...). One builder so every Core refusal looks the same.
 */
final class ProblemDetails
{
    /**
     * @param  array<string, mixed>  $extensions  extra members, for example ['errors' => [...]]
     */
    public static function response(
        Request $request,
        int $status,
        string $code,
        string $title,
        ?string $detail = null,
        array $extensions = [],
    ): JsonResponse {
        $body = [
            'type' => rtrim((string) config('app.url'), '/').'/problems/'.str_replace('_', '-', $code),
            'title' => $title,
            'status' => $status,
            'detail' => $detail ?? $title,
            'instance' => '/'.ltrim($request->path(), '/'),
            'code' => $code,
            ...$extensions,
        ];

        return new JsonResponse($body, $status, ['Content-Type' => 'application/problem+json']);
    }
}
