<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * Symfony's test request adds `Accept-Language: en-us,en;q=0.5` to every call. A real app call that sends no such
     * header has none, and since plan-WP-07 B-N6 the header decides the language of an /api/v1 answer. So a test call
     * carries the header only when the test sets it (as a header of the call, with withHeaders() or as a server variable).
     */
    public function call($method, $uri, $parameters = [], $cookies = [], $files = [], $server = [], $content = null)
    {
        if (! array_key_exists('HTTP_ACCEPT_LANGUAGE', $server) && ! array_key_exists('HTTP_ACCEPT_LANGUAGE', $this->serverVariables)) {
            $server['HTTP_ACCEPT_LANGUAGE'] = null;
        }

        return parent::call($method, $uri, $parameters, $cookies, $files, $server, $content);
    }
}
