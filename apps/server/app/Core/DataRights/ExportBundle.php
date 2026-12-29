<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use LogicException;

/**
 * What the sections put into one export (plan-WP-08 decision 30): each section its own data under its key, once, and
 * the stored files the export carries, each with its name in the zip (plan-WP-18 decision 51).
 */
final class ExportBundle
{
    /** @var array<string, array<array-key, mixed>> */
    private array $sections = [];

    /** A path a section made of its own words and numbers: no way out of the folder, and nothing a person typed. */
    private const string PLAIN_NAME = '~\A[A-Za-z0-9_-][A-Za-z0-9._-]*(/[A-Za-z0-9_-][A-Za-z0-9._-]*)*\z~';

    /** @var list<array{section: string, fileId: string, name: string}> */
    private array $files = [];

    /** @var array<string, true> the names in small letters: on Windows two names that differ in case are one file */
    private array $names = [];

    /** @param array<array-key, mixed> $data */
    public function put(string $section, array $data): self
    {
        if (array_key_exists($section, $this->sections)) {
            throw new LogicException("section {$section} is already in the export");
        }
        $this->sections[$section] = $data;

        return $this;
    }

    /**
     * A stored file (files.id) that goes into the export under $name, for example `files/3-1.jpg`. Whether it may go in is
     * asked when the export is built; one that may not makes the export fail, it is never left out in silence.
     */
    public function addFile(string $section, string $fileId, string $name): self
    {
        $key = strtolower($name);
        if (preg_match(self::PLAIN_NAME, $name) !== 1 || isset($this->names[$key])) {
            throw new LogicException("section {$section} gives a file a name that is not plain, or one that is taken");
        }
        $this->names[$key] = true;
        $this->files[] = ['section' => $section, 'fileId' => $fileId, 'name' => $name];

        return $this;
    }

    /** @return array<string, array<array-key, mixed>> */
    public function sections(): array
    {
        return $this->sections;
    }

    /** @return list<array{section: string, fileId: string, name: string}> in the order they were given */
    public function files(): array
    {
        return $this->files;
    }
}
