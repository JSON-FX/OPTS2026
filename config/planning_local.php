<?php

return [
    // This import boundary never runs outside local/testing, even when enabled.
    'enabled' => (bool) env('PLANNING_LOCAL_ENABLED', false),
    'token' => env('PLANNING_LOCAL_TOKEN'),
    'actor_id' => (int) env('PLANNING_LOCAL_ACTOR_ID', 0),
];
