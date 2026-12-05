<?php

declare(strict_types=1);

use Olgun\RustBridge\Data\NativeExtensionSpec;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Native\NativeExtensionDetector;

it('refuses a native extension spec with an empty name or a negative ABI version', function (): void {
    expect(fn () => new NativeExtensionSpec('  '))
        ->toThrow(InvalidArgumentException::class, 'Native extension name cannot be empty.')
        ->and(fn () => new NativeExtensionSpec('acme_ext', expectedAbiVersion: -1))
        ->toThrow(InvalidArgumentException::class, 'Expected ABI version cannot be negative.');

    expect((new NativeExtensionSpec('acme_ext', expectedAbiVersion: 0))->expectedAbiVersion)->toBe(0);
});

it('builds a spec with the <ext>_version and <ext>_abi_version convention and lists each symbol once', function (): void {
    $spec = NativeExtensionSpec::forExtension('acme_ext', 3, ['acme_run', 'acme_run', 'acme_ext_version']);

    expect($spec->versionFunction)->toBe('acme_ext_version')
        ->and($spec->abiVersionFunction)->toBe('acme_ext_abi_version')
        ->and($spec->requiredFunctions)->toBe(['acme_run', 'acme_ext_version'])
        ->and($spec->allRequiredFunctions())->toBe(['acme_run', 'acme_ext_version', 'acme_ext_abi_version']);

    $plain = new NativeExtensionSpec('acme_ext', requiredFunctions: ['acme_run'], versionFunction: '', abiVersionFunction: null);
    expect($plain->allRequiredFunctions())->toBe(['acme_run']);
});

it('reports a native extension that is not loaded', function (): void {
    $detector = new NativeExtensionDetector('acme_ext', 2, extensionLoadedProbe: fn (): bool => false);

    $status = $detector->inspect();

    expect($status->loaded)->toBeFalse()
        ->and($status->compatible)->toBeFalse()
        ->and($status->reason)->toBe('extension_not_loaded')
        ->and($status->expectedAbiVersion)->toBe(2)
        ->and($detector->extensionName())->toBe('acme_ext');

    try {
        $detector->assertCompatible();
        $this->fail('expected NativeExtensionException');
    } catch (NativeExtensionException $exception) {
        expect($exception->context()['reason'])->toBe('extension_not_loaded');
    }
});

it('names the first missing symbol of a loaded extension and still reads its version', function (): void {
    $detector = NativeExtensionDetector::fromSpec(
        NativeExtensionSpec::forExtension('acme_ext', 1, ['acme_run', 'acme_stop']),
        extensionLoadedProbe: fn (): bool => true,
        functionExistsProbe: fn (string $function): bool => $function !== 'acme_stop',
        versionProbe: fn (): string => '1.2.3',
    );

    $status = $detector->inspect();
    expect($status->loaded)->toBeTrue()
        ->and($status->compatible)->toBeFalse()
        ->and($status->reason)->toBe('missing_symbol:acme_stop')
        ->and($status->version)->toBe('1.2.3')
        ->and($status->abiVersion)->toBeNull();

    try {
        $detector->assertCompatible();
        $this->fail('expected NativeExtensionException');
    } catch (NativeExtensionException $exception) {
        expect($exception->context())->toMatchArray(['reason' => 'missing_symbol', 'missing_function' => 'acme_stop']);
    }
});

it('treats a loaded extension without an ABI function as compatible', function (): void {
    $detector = new NativeExtensionDetector(
        extensionName: 'acme_ext',
        expectedAbiVersion: 9,
        extensionLoadedProbe: fn (): bool => true,
        abiVersionFunction: 'acme_ext_abi_version_that_does_not_exist',
    );

    $status = $detector->assertCompatible();

    expect($status->compatible)->toBeTrue()
        ->and($status->abiVersion)->toBeNull()
        ->and($status->version)->toBeNull()
        ->and($status->reason)->toBeNull();
});

it('reports an ABI mismatch and refuses it in assertCompatible', function (): void {
    $detector = new NativeExtensionDetector(
        extensionName: 'acme_ext',
        expectedAbiVersion: 2,
        extensionLoadedProbe: fn (): bool => true,
        abiVersionProbe: fn (): int => 1,
    );

    $status = $detector->inspect();
    expect($status->compatible)->toBeFalse()
        ->and($status->reason)->toBe('abi_mismatch')
        ->and($status->abiVersion)->toBe(1);

    try {
        $detector->assertCompatible();
        $this->fail('expected NativeExtensionException');
    } catch (NativeExtensionException $exception) {
        expect($exception->context())->toMatchArray([
            'reason' => 'abi_mismatch',
            'expected_abi_version' => 2,
            'actual_abi_version' => 1,
            'extension_version' => null,
        ]);
    }
});

it('reads the version and ABI functions of the PHP runtime when no probe is given', function (): void {
    $detector = new NativeExtensionDetector(
        extensionName: 'json',
        expectedAbiVersion: getmypid(),
        requiredFunctions: ['json_encode'],
        versionFunction: 'phpversion',
        abiVersionFunction: 'getmypid',
    );

    $status = $detector->assertCompatible();

    expect($status->loaded)->toBeTrue()
        ->and($status->version)->toBe(PHP_VERSION)
        ->and($status->abiVersion)->toBe(getmypid());
});

it('inspects an extension once and then answers from its cache', function (): void {
    $calls = 0;
    $detector = new NativeExtensionDetector(
        extensionName: 'acme_ext',
        extensionLoadedProbe: function () use (&$calls): bool {
            $calls++;

            return true;
        },
        abiVersionProbe: fn (): int => 1,
    );

    $first = $detector->inspect();
    $detector->inspect();
    $detector->assertCompatible();

    expect($calls)->toBe(1)
        ->and($detector->inspect())->toBe($first);
});
