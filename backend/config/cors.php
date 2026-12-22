<?php

return [
    // The React client uses relative /api URLs via a same-origin reverse proxy.
    // Do not opt the API into cross-origin browser access.
    'paths' => [],
    'allowed_methods' => [],
    'allowed_origins' => [],
    'allowed_origins_patterns' => [],
    'allowed_headers' => [],
    'exposed_headers' => [],
    'max_age' => 0,
    'supports_credentials' => false,
];
