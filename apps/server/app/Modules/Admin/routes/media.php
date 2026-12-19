<?php

declare(strict_types=1);

// Group D (content): the public pictures GET /brand/logo/{file} and GET /media/{file} (plan-WP-09 decisions 28 and 44).
// Loaded OUTSIDE the web group: no session, no cookie; throttle:media only (counted per IP).
