<?php

declare(strict_types=1);

/*
 * The public parts of the keys that seal prescriptions (plan-WP-17 decision 23): number of the key => base64 of its 32 bytes. The secret
 * part of the newest one stands in the environment of the server (RX_SEAL_KEY_ID, RX_SEAL_SECRET) and nowhere here. A line is NEVER taken
 * out: without it nobody can check the papers of that time any more. Empty until the first real key is made (`prescriptions:seal-key`).
 */
return [];
