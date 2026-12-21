<?php

declare(strict_types=1);

namespace App\Modules\Admin\Http\Controllers;

use App\Core\Settings\ScopeTargetDirectory;
use App\Core\Settings\ScopeType;
use App\Modules\Admin\Http\Requests\Settings\ScopeTargetRequest;
use Illuminate\Http\JsonResponse;

/**
 * The editor's scope picker (plan-WP-09 decision 6): up to 20 targets of one scope type whose name holds the term,
 * sorted by name, as { data: [{ id, label }] }. A type that is not a scope target (global, or any other word) is 404.
 */
final class ScopeTargetController
{
    public const int LIMIT = 20;

    public function __construct(private readonly ScopeTargetDirectory $targets) {}

    public function __invoke(ScopeTargetRequest $request, string $type): JsonResponse
    {
        $scope = ScopeType::tryFrom($type);
        if ($scope === null || $scope === ScopeType::Global || ! $this->targets->answers($scope)) {
            abort(404);
        }

        return new JsonResponse(['data' => $this->targets->search($scope, $request->term(), self::LIMIT)]);
    }
}
