<?php

declare(strict_types=1);

use Olgun\RustBridge\Examples\AsyncFanout\AsyncFanoutServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelHttpServiceProvider;

// Register the standalone example Rust extensions on top of the auto-discovered
// pure RustBridgeServiceProvider, demonstrating third-party extension integration.
return [
    ImageVariantsServiceProvider::class,
    LaravelHttpServiceProvider::class,
    AsyncFanoutServiceProvider::class,
];
