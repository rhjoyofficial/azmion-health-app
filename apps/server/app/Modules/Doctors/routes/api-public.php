<?php

declare(strict_types=1);

// Group C, the public reads GET /api/v1/specialities, /doctors and /doctors/{id} (decision 48). Loaded in the `api` group
// below `api/v1`; `throttle:public`. A guest may ask, so each address stands on the public list of RouteCoverageTest.
