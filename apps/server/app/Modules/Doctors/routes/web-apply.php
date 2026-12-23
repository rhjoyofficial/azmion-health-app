<?php

declare(strict_types=1);

// Group A, apply (plan-WP-11 decisions 4 to 18, 46, 47): sign-up, the application, own documents, the onboarding consent
// and the own profile. The Policy abilities of an application have no model: `can:doctor_application.view` and its three
// brothers. The file route is named `doctors.credential-file` and answers with Http\Support\CredentialFileAnswer.
// The own profile opens with GET /console/profile, named `console.profile`, key `doctors.application.submit_own` (R8 (2)).
// Every console route here: ['auth', 'device-session', 'surface:console', 'idle', 'throttle:api'], then its key or Policy
// as middleware, below 'console'.
