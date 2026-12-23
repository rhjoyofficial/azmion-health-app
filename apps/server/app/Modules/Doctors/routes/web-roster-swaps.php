<?php

declare(strict_types=1);

// Group E2, swap and give-up requests (decision 45), on both surfaces. The abilities are ready in DutyShiftPolicy:
// requestSwap, answerSwap, withdrawSwap, manageMembers.
// Every console route here: ['auth', 'device-session', 'surface:console', 'idle', 'throttle:api'], then its key or Policy
// as middleware, below 'console'.
