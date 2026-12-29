<?php

declare(strict_types=1);

use App\Modules\Calls\Broadcasting\ConsultChannel;
use App\Models\User;
use Illuminate\Support\Facades\Broadcast;

// Broadcast channels: each with its own rule (who may listen) and a line in tests/Feature/Foundation/BroadcastChannelsTest.php.

// plan-WP-15 decision 16: "you have something new", to the login itself and nobody else.
Broadcast::channel('users.{id}', fn (User $user, string $id): bool => $user->status === 'active' && $user->id === strtolower($id));
// plan-WP-16: a call and what is new in it, to whoever may come into it.
Broadcast::channel('consults.{consult}', ConsultChannel::class);
