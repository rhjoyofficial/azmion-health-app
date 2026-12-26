<?php

declare(strict_types=1);

namespace App\Core\Ui;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Translation\FileLoader;
use Illuminate\Translation\Translator;

/**
 * Laravel's translator, but the word files are read one by one, when a text asks for them: `site.doctors.heading` comes from
 * lang/json/site/<language>.json, and the first part of a key is always the name of its folder (WordsLoadingTest). Laravel
 * itself reads every file of the language with the first text; with more than thirty of them that was the largest part of
 * a page of the website (NFR-03). Nothing outlives the request, so nothing needs clearing.
 */
final class WordFiles extends Translator
{
    /** @var array<string, true> "language/name" of the files already looked for */
    private array $read = [];

    public function __construct(Translator $laravel, private readonly Filesystem $files, private readonly string $folder)
    {
        parent::__construct($laravel->getLoader(), $laravel->getLocale());
        $this->setFallback($laravel->getFallback());
    }

    /**
     * @param  string  $key
     * @param  array<string, mixed>  $replace
     * @param  string|null  $locale
     * @param  bool  $fallback
     * @return string|array<array-key, mixed>
     */
    public function get($key, array $replace = [], $locale = null, $fallback = true)
    {
        $this->readFileOf((string) $key, $locale ?: $this->locale);

        return parent::get($key, $replace, $locale, $fallback);
    }

    private function readFileOf(string $key, string $locale): void
    {
        $name = explode('.', $key, 2)[0];
        if (isset($this->read["{$locale}/{$name}"]) || preg_match('/\A[a-z0-9_]+\z/', $name) !== 1) {
            return;
        }
        $this->read["{$locale}/{$name}"] = true;

        // What Laravel has of its own for this language first; then one folder, with Laravel's own checks of path and JSON.
        $this->load('*', '*', $locale);
        $words = (new FileLoader($this->files, "{$this->folder}/{$name}"))->load($locale, '*', '*');
        $this->loaded['*']['*'][$locale] = [...$this->loaded['*']['*'][$locale] ?? [], ...$words];
    }
}
