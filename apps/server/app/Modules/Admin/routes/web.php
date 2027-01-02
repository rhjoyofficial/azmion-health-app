<?php

declare(strict_types=1);

// Admin web routes (plan-WP-09): loaded by AdminServiceProvider inside the web group (session, CSRF, SetLocale).
// The lead owns this file; each group owns exactly one of the files below and writes its routes only there.

require __DIR__.'/settings.php';
require __DIR__.'/rules.php';
require __DIR__.'/content.php';
require __DIR__.'/cms.php';
require __DIR__.'/cms-topics.php';
require __DIR__.'/recordings.php';
require __DIR__.'/audit.php';
require __DIR__.'/work.php';
