<?php

declare(strict_types=1);

use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Tests\Support\Endpoints;

it('exits 1 and shows UNREACHABLE when the default sidecar does not answer', function (): void {
    config()->set('rust_bridge.sidecar.endpoint', Endpoints::closedTcp());
    config()->set('rust_bridge.sidecar.connect_timeout_seconds', 0.5);

    $this->artisan('rust-bridge:status')
        ->expectsOutputToContain('UNREACHABLE')
        ->expectsOutputToContain('Could not connect to the Rust sidecar')
        ->assertExitCode(1);
});

it('exits 0 and shows the version, protocol and modules of a live default sidecar', function (): void {
    $stub = Endpoints::scripted();
    try {
        config()->set('rust_bridge.sidecar.endpoint', $stub->readyEndpoint);

        $this->artisan('rust-bridge:status')
            ->expectsOutputToContain('OK (v9.9.9, protocol 1, modules: stub-module)')
            ->assertExitCode(0);
    } finally {
        $stub->stop();
    }
});

it('exits 1 when a named sidecar is unreachable, even when the default sidecar is live', function (): void {
    $stub = Endpoints::scripted();
    $dead = Endpoints::closedTcp();
    try {
        config()->set('rust_bridge.sidecar.endpoint', $stub->readyEndpoint);
        RustBridge::registerSidecar('acme', new SidecarEndpointConfig($dead, connectTimeoutSeconds: 0.5));

        $this->artisan('rust-bridge:status')
            ->expectsOutputToContain(sprintf('UNREACHABLE (%s)', $dead))
            ->assertExitCode(1);
    } finally {
        $stub->stop();
    }
});

it('shows a live named sidecar with its endpoint, version and modules', function (): void {
    // The stub serves one connection at a time, so each sidecar gets its own stub.
    $default = Endpoints::scripted();
    $named = Endpoints::scripted();
    try {
        config()->set('rust_bridge.sidecar.endpoint', $default->readyEndpoint);
        config()->set('rust_bridge.sidecar.read_timeout_seconds', 5.0);
        RustBridge::registerSidecar('acme', new SidecarEndpointConfig($named->readyEndpoint, readTimeoutSeconds: 5.0));

        $this->artisan('rust-bridge:status')
            ->expectsOutputToContain(sprintf('OK (%s, v9.9.9, modules: stub-module)', $named->readyEndpoint))
            ->assertExitCode(0);
    } finally {
        $default->stop();
        $named->stop();
    }
});

it('exits 0 with --no-probe and connects to no sidecar', function (): void {
    $dead = Endpoints::closedTcp();
    config()->set('rust_bridge.sidecar.endpoint', $dead);
    config()->set('rust_bridge.sidecar.auth_token', 'token');
    config()->set('rust_bridge.sidecar.circuit_breaker.enabled', true);
    RustBridge::registerSidecar('acme', new SidecarEndpointConfig($dead));

    $this->artisan('rust-bridge:status', ['--no-probe' => true])
        ->expectsOutputToContain('skipped (--no-probe)')
        ->expectsOutputToContain(sprintf('%s (probe skipped)', $dead))
        ->expectsOutputToContain('configured')
        ->expectsOutputToContain('enabled')
        ->doesntExpectOutputToContain('UNREACHABLE')
        ->assertExitCode(0);
});

it('shows none when no Rust module is registered', function (): void {
    $this->app->instance(BridgeManager::class, new BridgeManager($this->app));

    $this->artisan('rust-bridge:status', ['--no-probe' => true])
        ->expectsOutputToContain('none')
        ->assertExitCode(0);
});

it('exits with an error when the configured backend mode is invalid', function (): void {
    config()->set('rust_bridge.native.backend', 'turbo');

    expect(fn () => $this->artisan('rust-bridge:status', ['--no-probe' => true])->run())
        ->toThrow(Olgun\RustBridge\Exceptions\NativeExtensionException::class, 'Invalid rust_bridge.native.backend value "turbo"');
});
