<?php

// Broadcast channels. None yet, on purpose (plan-WP-07 B-X2): nothing in the build broadcasts or subscribes, and the
// starter kit's private channel `App.Models.User.{id}` was removed. The module that first needs live updates adds its
// channel here with its own authorisation rule (who may listen) and a test for it;
// tests/Feature/Foundation/BroadcastChannelsTest.php then lists it.
