<?php

declare(strict_types=1);

use Inertia\Testing\AssertableInertia as Assert;

// The browser brand test (resources/js/kit/theme/brand.browser.test.tsx) paints the alternative
// brand from a fixture. This keeps the fixture equal to what the server really sends for
// /dev/ui-kit?brand=alt, so the browser proof is end to end (plan-WP-06 R16, CR-12).

it('keeps the browser brand fixture equal to the server brand of the alt switch', function (): void {
    uiKitEnvironment('local', true, true);
    uiKitRegister();
    $this->withoutVite();

    $fixture = json_decode(
        (string) file_get_contents(resource_path('js/kit/test/fixtures/alt-brand-css-vars.json')),
        true,
        flags: JSON_THROW_ON_ERROR,
    );

    $this->get('/dev/ui-kit?brand=alt')
        ->assertOk()
        ->assertInertia(fn (Assert $page): Assert => $page
            ->where('brand.css_vars', $fixture));
});
