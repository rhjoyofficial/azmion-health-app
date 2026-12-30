<?php

declare(strict_types=1);

namespace App\Core\Documents;

use App\Core\Files\FileRefused;
use App\Core\Files\PdfPageCount;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * The container `pdf` of infra/local/compose.yaml: Gotenberg 9 with a Chromium that opens no address and no file and runs no script. It
 * gets the page and our fonts and nothing else. It says 200 also when something is missing from the page, so a font that did not load is
 * asked to be a failure, and the answer is read through as strictly as an upload.
 */
final class GotenbergPdfMaker implements PdfMaker
{
    private const int MAX_BYTES = 5 * 1048576;

    public function make(PrintPage $page): string
    {
        $request = Http::connectTimeout(config()->integer('core.pdf.connect_seconds'))->timeout(config()->integer('core.pdf.total_seconds'))
            ->withoutRedirecting()->attach('files', $page->html, 'index.html');
        foreach (PrintPage::FONTS as $font) {
            $request->attach('files', self::font($font), $font);
        }

        try {
            $answer = $request->post(config()->string('core.pdf.url').'/forms/chromium/convert/html',
                ['preferCssPageSize' => 'true', 'printBackground' => 'true', 'failOnResourceLoadingFailed' => 'true']);
        } catch (ConnectionException) {
            // Its message names the address.
            throw PdfNotMade::away('the maker did not answer in time');
        }
        if ($answer->serverError() || $answer->tooManyRequests()) {
            throw PdfNotMade::away("the maker answered {$answer->status()}");
        }
        if ($answer->status() !== 200) {
            throw PdfNotMade::wrong("the maker answered {$answer->status()}");
        }

        return self::checked($answer->body(), $page);
    }

    private static function checked(string $pdf, PrintPage $page): string
    {
        if (strlen($pdf) > self::MAX_BYTES || ! str_starts_with($pdf, '%PDF-')) {
            throw PdfNotMade::wrong('the answer is no PDF');
        }
        $stream = fopen('php://temp', 'r+b') ?: throw new RuntimeException('no temporary stream');
        try {
            fwrite($stream, $pdf);
            rewind($stream);
            $found = PdfPageCount::of($stream);
        } catch (FileRefused $e) {
            throw PdfNotMade::wrong("the answer is not a whole PDF ({$e->reason})");
        } finally {
            fclose($stream);
        }

        return $page->mayHave($found) ? $pdf
            : throw PdfNotMade::wrong("{$found} pages instead of {$page->pages}".($page->atMost === null ? '' : " to {$page->atMost}"));
    }

    private static function font(string $name): string
    {
        return file_get_contents(PrintPage::fontPath($name)) ?: throw new RuntimeException("the font {$name} is missing");
    }
}
