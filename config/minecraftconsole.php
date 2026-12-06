<?php

return [
    'rcon_port' => 25575,
    'console_port' => 25576,
    'connect_timeout' => 5,
    'history_timeout' => 5,
    'reconnect_max_delay' => 30,
    'reconnect_initial_delay' => 2,
    'redis_channel' => 'laravel:minecraft-console:control',
    'redis_reconnect_delay' => 5,
    'reconciliation_interval' => 300,
];
