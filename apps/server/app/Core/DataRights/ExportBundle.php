<?php

declare(strict_types=1);

namespace App\Core\DataRights;

use LogicException;

/**
 * What the sections put into one export (plan-WP-08 decision 30): each section its own data under its key, once, and
 * the ids of the files the export carries.
 */
final class ExportBundle
{
    /** @var array<string, array<array-key, mixed>> */
    private array $sections = [];

    /** @var array<string, list<string>> */
    private array $files = [];

    /** @param array<array-key, mixed> $data */
    public function put(string $section, array $data): self
    {
        if (array_key_exists($section, $this->sections)) {
            throw new LogicException("section {$section} is already in the export");
        }
        $this->sections[$section] = $data;

        return $this;
    }

    public function addFile(string $section, string $fileId): self
    {
        $this->files[$section][] = $fileId;

        return $this;
    }

    /** @return array<string, array<array-key, mixed>> */
    public function sections(): array
    {
        return $this->sections;
    }

    /** @return array<string, list<string>> */
    public function fileIds(): array
    {
        return $this->files;
    }
}
