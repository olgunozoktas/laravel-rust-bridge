<?php

declare(strict_types=1);

use Olgun\RustBridge\Enums\BackendMode;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Exceptions\RustBridgeException;
use Olgun\RustBridge\Exceptions\SidecarTransportException;

it('reads a backend mode from an enum, or from a string in any case and with spaces', function (): void {
    expect(BackendMode::fromConfig(BackendMode::Native))->toBe(BackendMode::Native)
        ->and(BackendMode::fromConfig('auto'))->toBe(BackendMode::Auto)
        ->and(BackendMode::fromConfig('  NATIVE '))->toBe(BackendMode::Native)
        ->and(BackendMode::fromConfig("Php\n"))->toBe(BackendMode::Php);
});

it('refuses an unknown backend mode and names the value it got', function (mixed $value, string $shown): void {
    try {
        BackendMode::fromConfig($value);
        $this->fail('expected NativeExtensionException');
    } catch (NativeExtensionException $exception) {
        expect($exception->getMessage())->toContain(sprintf('Invalid rust_bridge.native.backend value "%s"', $shown))
            ->and($exception->context()['configured_mode'])->toBe($shown)
            ->and($exception->context()['allowed_modes'])->toBe(['auto', 'native', 'php']);
    }
})->with([
    'unknown word' => ['turbo', 'turbo'],
    'empty string' => ['', ''],
    'integer' => [5, '5'],
    'null' => [null, 'null'],
    'array' => [['native'], 'array'],
]);

it('builds every NativeExtensionException with its reason in the context', function (): void {
    $missing = NativeExtensionException::missingExtension('acme_ext');
    expect($missing)->toBeInstanceOf(RustBridgeException::class)
        ->and($missing->getMessage())->toContain('"acme_ext" is not loaded')
        ->and($missing->context())->toMatchArray(['extension' => 'acme_ext', 'reason' => 'extension_not_loaded', 'php_version' => PHP_VERSION]);

    $symbol = NativeExtensionException::missingSymbol('acme_ext', 'acme_run');
    expect($symbol->getMessage())->toContain('required function "acme_run" is missing')
        ->and($symbol->context())->toMatchArray(['missing_function' => 'acme_run', 'reason' => 'missing_symbol']);

    $abi = NativeExtensionException::incompatibleAbi('acme_ext', 2, 1, '0.4.0');
    expect($abi->getMessage())->toContain('(version 0.4.0) reports ABI version 1, but this module requires ABI version 2')
        ->and($abi->context())->toMatchArray([
            'expected_abi_version' => 2,
            'actual_abi_version' => 1,
            'extension_version' => '0.4.0',
            'reason' => 'abi_mismatch',
        ]);
    expect(NativeExtensionException::incompatibleAbi('acme_ext', 2, 1)->getMessage())->toContain('(version unknown)');

    $fallback = NativeExtensionException::missingFallback('acme-module', 'acme_ext');
    expect($fallback->getMessage())->toContain('Native module "acme-module" has no pure PHP fallback')
        ->and($fallback->context())->toMatchArray(['module' => 'acme-module', 'reason' => 'no_php_fallback']);

    $cause = new RuntimeException('decoder died');
    $failed = NativeExtensionException::processingFailed('decoder died', $cause);
    expect($failed->getMessage())->toBe('Native Rust processing failed: decoder died')
        ->and($failed->getPrevious())->toBe($cause)
        ->and($failed->context())->toBe(['reason' => 'decoder died']);
});

it('marks only availability failures of the sidecar as transport failures', function (): void {
    $transportFailures = [
        SidecarTransportException::connectionFailed('tcp://127.0.0.1:1', '[61] refused'),
        SidecarTransportException::timeout('tcp://127.0.0.1:1', 1.5, 'mod', 'act'),
        SidecarTransportException::circuitOpen('mod', 'act', 2.3456),
        SidecarTransportException::protocolError('tcp://127.0.0.1:1', 'bad line'),
    ];
    foreach ($transportFailures as $exception) {
        expect($exception->isTransportFailure())->toBeTrue();
    }

    expect(SidecarTransportException::invalidRequest('tcp://127.0.0.1:1', 'bad payload')->isTransportFailure())->toBeFalse()
        ->and(SidecarTransportException::rpcError('mod', 'act', 'INVALID_INPUT', 'no')->isTransportFailure())->toBeFalse()
        ->and((new SidecarTransportException('no context'))->isTransportFailure())->toBeFalse();
});

it('puts the endpoint, timing and error code of a sidecar failure in its message and context', function (): void {
    $connect = SidecarTransportException::connectionFailed('unix:///run/x.sock', '[2] No such file');
    expect($connect->getMessage())->toContain('Could not connect to the Rust sidecar at "unix:///run/x.sock": [2] No such file')
        ->and($connect->context())->toMatchArray(['endpoint' => 'unix:///run/x.sock', 'reason' => '[2] No such file']);

    $timeout = SidecarTransportException::timeout('tcp://127.0.0.1:9', 0.25, 'laravel-http', 'send_batch');
    expect($timeout->getMessage())->toBe('Timed out after 0.25s waiting for sidecar response from "tcp://127.0.0.1:9" on laravel-http.send_batch.')
        ->and($timeout->context())->toMatchArray(['timeout_seconds' => 0.25, 'module' => 'laravel-http', 'action' => 'send_batch']);

    $open = SidecarTransportException::circuitOpen('mod', 'act', 2.34567);
    expect($open->getMessage())->toContain('failing fast for 2.35s')
        ->and($open->context()['retry_after_seconds'])->toBe(2.346);

    $rpc = SidecarTransportException::rpcError('mod', 'act', 'UNAUTHORIZED', 'bad token');
    expect($rpc->getMessage())->toBe('Rust sidecar rejected mod.act [UNAUTHORIZED]: bad token')
        ->and($rpc->context()['error_code'])->toBe('UNAUTHORIZED');

    expect(SidecarTransportException::invalidRequest('tcp://h:1', 'too deep')->getMessage())
        ->toBe('Invalid sidecar request for "tcp://h:1": too deep')
        ->and(SidecarTransportException::protocolError('tcp://h:1', 'bad')->getMessage())
        ->toBe('Invalid protocol response from sidecar "tcp://h:1": bad');
});

it('gives a base RustBridgeException an empty context by default', function (): void {
    $exception = new RustBridgeException('plain', code: 7);

    expect($exception->context())->toBe([])
        ->and($exception->getCode())->toBe(7)
        ->and($exception)->toBeInstanceOf(RuntimeException::class);
});
