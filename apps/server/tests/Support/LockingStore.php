<?php

declare(strict_types=1);

namespace Tests\Support;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;

/**
 * A store with object lock, as far as the lists of seals ask it (the `handler` of an S3 client). What it says and what it does can be set apart:
 * a store may say that it locks and not do it.
 */
final class LockingStore
{
    /** @var array<string, array{version: string, body: string, mode: ?string, until: ?string}> key => the newest version */
    public array $objects = [];

    public bool $saysItLocks = true;

    public bool $keepsTheDate = true;

    public bool $letsGo = false;

    public bool $letsUsAsk = true;

    public bool $answers = true;

    /** The disk `seal_lists` talks to this store from here on, and the lists lie there. */
    public static function install(): self
    {
        $store = new self;
        config()->set('core.rx_seal.list_disk', 'seal_lists');
        config()->set('filesystems.disks.seal_lists', [...config()->array('filesystems.disks.seal_lists'), 'key' => 'key', 'secret' => 'secret', 'bucket' => 'lists',
            'endpoint' => 'https://store.invalid', 'handler' => $store]);

        return $store;
    }

    public function __invoke(CommandInterface $command): PromiseInterface
    {
        if (! $this->answers) {
            return Create::rejectionFor(new S3Exception('no answer from store.invalid', $command, ['connection_error' => true]));
        }
        if (! $this->letsUsAsk && str_contains($command->getName(), 'GetObjectLock')) {
            return $this->refuse($command, 'AccessDenied', 403);
        }
        $key = (string) $command['Key'];
        $there = $this->objects[$key] ?? null;

        return match ($command->getName()) {
            'PutObject' => $this->put($command, $key),
            'GetObject' => $there === null ? $this->refuse($command, 'NoSuchKey', 404) : $this->answer(['Body' => Utils::streamFor($there['body'])]),
            'ListObjectsV2' => $this->answer(['Contents' => array_map(static fn (string $one): array => ['Key' => $one, 'Size' => 1, 'LastModified' => '2027-01-15'], array_keys($this->objects))]),
            'DeleteObject' => $this->delete($command, $key),
            'GetObjectLockConfiguration' => $this->saysItLocks ? $this->answer(['ObjectLockConfiguration' => ['ObjectLockEnabled' => 'Enabled']])
                : $this->refuse($command, 'ObjectLockConfigurationNotFoundError', 404),
            'GetObjectRetention' => ($there['mode'] ?? null) === null ? $this->refuse($command, 'NoSuchObjectLockConfiguration', 404)
                : $this->answer(['Retention' => ['Mode' => $there['mode'], 'RetainUntilDate' => $there['until']]]),
            default => $this->refuse($command, 'NotImplemented', 501),
        };
    }

    private function put(CommandInterface $command, string $key): PromiseInterface
    {
        $version = 'v'.(count($this->objects) + 1);
        $until = $command['ObjectLockRetainUntilDate'];
        $this->objects[$key] = ['version' => $version, 'body' => (string) Utils::streamFor($command['Body']), 'mode' => $this->keepsTheDate ? $command['ObjectLockMode'] : null,
            'until' => $until === null ? null : (is_string($until) ? $until : $until->format('c'))];

        return $this->answer(['VersionId' => $version]);
    }

    /** Without the number of a version a store with a lock only hides the object, and that is no proof of anything. */
    private function delete(CommandInterface $command, string $key): PromiseInterface
    {
        if (! $this->letsGo && $command['VersionId'] !== null) {
            return $this->refuse($command, 'AccessDenied', 403);
        }
        unset($this->objects[$key]);

        return $this->answer([]);
    }

    /** @param  array<string, mixed>  $data */
    private function answer(array $data): PromiseInterface
    {
        return Create::promiseFor(new Result($data));
    }

    private function refuse(CommandInterface $command, string $code, int $status): PromiseInterface
    {
        return Create::rejectionFor(new S3Exception($code, $command, ['code' => $code, 'response' => new Response($status)]));
    }
}
