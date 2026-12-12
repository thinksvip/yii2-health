<?php

use Illuminate\Foundation\Application;

if (!is_dir(__DIR__ . '/cache')) {
    mkdir(__DIR__ . '/cache');
}

return Application::configure(dirname(__DIR__))
    ->withExceptions()
    ->withMiddleware()
    ->withRouting()
    ->create();
