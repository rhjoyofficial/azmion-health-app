<?php

declare(strict_types=1);

namespace App\Core\Ui;

/** One line of "what waits" on the home page of a patient. The words are `home.waits.<key>`; each line leads to the page that settles it. */
final readonly class HomeLine
{
    /**
     * @param  string|null  $at  a day (Y-m-d) or a moment (ISO 8601 UTC)
     * @param  string|null  $title  a text of ours that may stand where somebody else can read it; never a word about health
     */
    public function __construct(public string $key, public string $url, public ?int $count = null, public ?int $taka = null, public ?string $at = null, public ?string $title = null) {}

    /** @return array{key: string, count: int|null, taka: int|null, at: string|null, title: string|null, url: string} HomeWait of types/auth-pages.d.ts */
    public function toArray(): array
    {
        return ['key' => $this->key, 'count' => $this->count, 'taka' => $this->taka, 'at' => $this->at, 'title' => $this->title, 'url' => $this->url];
    }
}
