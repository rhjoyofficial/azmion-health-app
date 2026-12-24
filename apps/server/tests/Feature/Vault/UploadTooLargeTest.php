<?php

declare(strict_types=1);

use Illuminate\Testing\TestResponse;
use Tests\Support\PeopleFixtures;
use Tests\Support\VaultFixtures;
use Tests\Support\VaultPapers;

/*
 * plan-WP-18 decision 13 (e): a body above PHP's own limit never reaches a route. It answers 413 with the words of the upload,
 * never a 500 and never a page.
 */

beforeEach(function (): void {
    VaultFixtures::boot();
    [$this->user, $this->person] = PeopleFixtures::patient();
    $this->upload = VaultPapers::upload($this->user, $this->person);
});

/** @param array<string, string> $headers */
function utlPost(string $url, array $headers = []): TestResponse
{
    expect(ini_get('post_max_size'))->not->toBe('0');

    return test()->withHeaders($headers + ['Accept' => 'application/json'])->withServerVariables(['CONTENT_LENGTH' => '99999999999'])->post($url);
}

it('answers a page that is far too large with the words of the page', function (string $locale, string $words): void {
    PeopleFixtures::web($this->user);
    test()->withUnencryptedCookie('locale', $locale);

    utlPost("/app/people/{$this->person->id}/vault/uploads/{$this->upload->id}/pages")
        ->assertStatus(413)->assertHeader('Content-Type', 'application/problem+json')
        ->assertJsonPath('code', 'page_too_large')->assertJsonPath('title', $words);
    expect($this->upload->refresh()->status)->toBe('reduced');
})->with([
    'en' => ['en', 'This page is too large. Take the photo again, or choose a smaller file.'],
    'bn' => ['bn', 'এই পাতাটি বেশি বড়। আবার ছবি তুলুন, অথবা ছোট ফাইল বেছে নিন।'],
]);

it('answers the app the same', function (): void {
    utlPost("/api/v1/profiles/{$this->person->id}/uploads/{$this->upload->id}/pages", PeopleFixtures::app($this->user) + ['Accept-Language' => 'en'])
        ->assertStatus(413)->assertJsonPath('code', 'page_too_large')
        ->assertJsonPath('title', 'This page is too large. Take the photo again, or choose a smaller file.');
});

// The pages of a PDF are kept without it, so the answer is the one a PDF above the setting gets.
it('says of an original PDF that only the PDF was not kept', function (string $address): void {
    PeopleFixtures::web($this->user);
    $url = ['web' => "/app/people/{$this->person->id}/vault", 'app' => "/api/v1/profiles/{$this->person->id}"][$address];

    utlPost("{$url}/uploads/{$this->upload->id}/original", ['Accept-Language' => 'en'])
        ->assertStatus(413)->assertJsonPath('code', 'pdf_not_kept')->assertJsonPath('reason', 'size')->assertJsonPath('mb', 10);
})->with(['web', 'app']);

it('leaves every other address as it was', function (): void {
    utlPost("/api/v1/profiles/{$this->person->id}/vault-items")->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
});
