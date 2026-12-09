<?php

declare(strict_types=1);

use App\Core\Health\HealthCheck;
use App\Core\Health\HealthReport;
use cebe\openapi\Reader;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

/**
 * FR-FND-13: real API answers must match openapi/openapi.yaml.
 */
function assertMatchesOpenApi(string $path, string $method, TestResponse $response): void
{
    $validator = (new ValidatorBuilder)
        ->fromYamlFile(base_path('openapi/openapi.yaml'))
        ->getResponseValidator();

    $factory = new Psr17Factory;
    $psrResponse = (new PsrHttpFactory($factory, $factory, $factory, $factory))
        ->createResponse($response->baseResponse);

    $validator->validate(new OperationAddress($path, $method), $psrResponse);
}

beforeEach(fn () => RateLimiter::clear('health'));

it('health answers match the OpenAPI file', function (bool $passes, int $status) {
    $check = new class($passes) implements HealthCheck
    {
        public function __construct(private bool $passes) {}

        public function name(): string
        {
            return 'database';
        }

        public function run(): void
        {
            if (! $this->passes) {
                throw new RuntimeException('down');
            }
        }
    };
    app()->instance(HealthReport::class, new HealthReport([$check]));

    $response = $this->getJson('/api/v1/health')->assertStatus($status);

    assertMatchesOpenApi('/health', 'get', $response);
})->with([
    'all ok' => [true, 200],
    'one failing' => [false, 503],
]);

it('the OpenAPI file itself is valid', function () {
    $openApi = Reader::readFromYamlFile(base_path('openapi/openapi.yaml'));

    expect($openApi->validate())->toBeTrue(implode(PHP_EOL, $openApi->getErrors()));
});
