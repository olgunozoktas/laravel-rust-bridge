<?php

declare(strict_types=1);

use Illuminate\Contracts\Foundation\Application;
use Olgun\RustBridge\BridgeManager;
use Olgun\RustBridge\Contracts\RustModuleDefinition;
use Olgun\RustBridge\Data\ModuleDiagnostic;
use Olgun\RustBridge\Data\SidecarEndpointConfig;
use Olgun\RustBridge\Exceptions\SidecarTransportException;
use Olgun\RustBridge\Modules\BridgeContext;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

it('reads max_response_bytes from a named sidecar array and defaults it to 16 MiB', function (): void {
    $configured = SidecarEndpointConfig::fromArray(['endpoint' => 'tcp://127.0.0.1:1', 'max_response_bytes' => 4096]);
    $default = SidecarEndpointConfig::fromArray(['endpoint' => 'tcp://127.0.0.1:1']);

    expect($configured->maxResponseBytes)->toBe(4096)
        ->and($configured->__debugInfo()['maxResponseBytes'])->toBe(4096)
        ->and($default->maxResponseBytes)->toBe(SidecarTransport::DEFAULT_MAX_RESPONSE_BYTES)
        ->and(SidecarTransport::DEFAULT_MAX_RESPONSE_BYTES)->toBe(16 * 1024 * 1024);
});

it('applies max_response_bytes to a named sidecar connection', function (): void {
    $stub = ProcessHelper::startAndWaitReady([PHP_BINARY, dirname(__DIR__).'/Support/scripted_sidecar.php']);
    try {
        $manager = app(BridgeManager::class);
        $manager->registerSidecar('limited', SidecarEndpointConfig::fromArray([
            'endpoint' => $stub->readyEndpoint,
            'max_response_bytes' => 100_000,
        ]));
        $transport = $manager->sidecar('limited');

        expect($transport->call('t', 'huge', ['bytes' => 50_000])['conn'])->toBe(1);
        expect(fn () => $transport->call('t', 'huge', ['bytes' => 300_000]))
            ->toThrow(SidecarTransportException::class, 'exceeds the 100000 byte limit');
    } finally {
        $stub->stop();
    }
});

it('applies max_response_bytes from config/rust_bridge.php sidecars', function (): void {
    $stub = ProcessHelper::startAndWaitReady([PHP_BINARY, dirname(__DIR__).'/Support/scripted_sidecar.php']);
    try {
        config()->set('rust_bridge.sidecars.configured', [
            'endpoint' => $stub->readyEndpoint,
            'max_response_bytes' => 100_000,
        ]);

        expect(fn () => app(BridgeManager::class)->sidecar('configured')->call('t', 'huge', ['bytes' => 300_000]))
            ->toThrow(SidecarTransportException::class, 'exceeds the 100000 byte limit');
    } finally {
        $stub->stop();
    }
});

it('passes the same runtime context to every module() resolution', function (): void {
    $definition = new class implements RustModuleDefinition
    {
        /** @var list<BridgeContext> */
        public array $contexts = [];

        public function name(): string
        {
            return 'context-probe';
        }

        public function transport(): string
        {
            return 'custom';
        }

        public function contract(): ?string
        {
            return null;
        }

        public function package(): ?string
        {
            return null;
        }

        public function resolve(Application $app, BridgeContext $context): object
        {
            $this->contexts[] = $context;

            return new stdClass;
        }

        public function diagnose(Application $app, BridgeContext $context): ModuleDiagnostic
        {
            return new ModuleDiagnostic(name: 'context-probe', transport: 'custom', package: null, contract: null, status: 'ok', detail: '');
        }
    };

    $manager = app(BridgeManager::class)->registerModule($definition);
    $manager->module('context-probe');
    $manager->flushResolvedModules();
    $manager->module('context-probe');

    expect($definition->contexts)->toHaveCount(2)
        ->and($definition->contexts[0])->toBe($definition->contexts[1])
        ->and($definition->contexts[0]->probeSidecars)->toBeFalse();
});
