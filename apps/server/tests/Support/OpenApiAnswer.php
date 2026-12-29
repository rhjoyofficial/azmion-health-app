<?php

declare(strict_types=1);

namespace Tests\Support;

use Illuminate\Testing\TestResponse;
use League\OpenAPIValidation\PSR7\Exception\ValidationFailed;
use League\OpenAPIValidation\PSR7\OperationAddress;
use League\OpenAPIValidation\PSR7\ResponseValidator;
use League\OpenAPIValidation\PSR7\ValidatorBuilder;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Assert;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;

/** Holds a real answer of the API to the shape openapi/openapi.yaml gives for its path, method and status (FR-FND-13). */
final class OpenApiAnswer
{
    private static ?ResponseValidator $validator = null;

    /** @param  string  $path  as the file writes it */
    public static function assertMatches(string $path, string $method, TestResponse $answer): void
    {
        self::$validator ??= (new ValidatorBuilder)->fromYamlFile(base_path('openapi/openapi.yaml'))->getResponseValidator();
        $factory = new Psr17Factory;
        $wrong = [];
        try {
            self::$validator->validate(new OperationAddress($path, $method), (new PsrHttpFactory($factory, $factory, $factory, $factory))->createResponse($answer->baseResponse));
        } catch (ValidationFailed $e) {
            for ($cause = $e; $cause !== null; $cause = $cause->getPrevious()) {
                $wrong[] = $cause->getMessage();
            }
        }
        Assert::assertSame([], $wrong, "{$method} {$path} does not answer as openapi.yaml says");
    }
}
