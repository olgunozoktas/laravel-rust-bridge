<?php

declare(strict_types=1);

/**
 * Orchestrates the three-tier benchmark on identical input fixtures and encoder settings:
 *   1. Pure PHP GD implementation (GdImageVariantGenerator)
 *   2. PHP calling the ext-php-rs native extension (NativeImageVariantGenerator)
 *   3. Direct Rust core (laravel-rust-bridge-bench calling bridge-image-variants directly)
 *
 * Reports wall-clock time, p95 latency, CPU time, application-level speedup (PHP GD vs PHP->Rust),
 * and integration overhead (PHP->Rust vs Direct Rust) separately.
 */
$root = dirname(__DIR__);
$options = getopt('', ['iterations::', 'warmup::', 'quality::', 'effort::', 'widths::', 'extension::', 'bench-bin::', 'json-out::', 'profile']);

$iterations = max(1, (int) ($options['iterations'] ?? 20));
$warmup = max(0, (int) ($options['warmup'] ?? 3));
$quality = (int) ($options['quality'] ?? 80);
$effort = (int) ($options['effort'] ?? 4);
$profile = array_key_exists('profile', $options);
$widths = (string) ($options['widths'] ?? '768,960,1536');
$jsonOut = isset($options['json-out']) ? (string) $options['json-out'] : null;

$fixturePath = $root.'/benchmarks/fixtures/screenshot-1920x1080.png';
if (! is_file($fixturePath)) {
    $genCmd = [PHP_BINARY, $root.'/benchmarks/fixtures/generate_fixture.php', $fixturePath];
    $genExit = runPassthrough($genCmd);
    if ($genExit !== 0) {
        fwrite(STDERR, "Failed to generate benchmark fixture.\n");
        exit(1);
    }
}

$extensionPath = isset($options['extension']) && is_string($options['extension'])
    ? $options['extension']
    : detectExtensionBinary($root);

$benchBinary = isset($options['bench-bin']) && is_string($options['bench-bin'])
    ? $options['bench-bin']
    : $root.'/target/release/laravel-rust-bridge-bench';

if ($extensionPath === null || ! is_file($extensionPath)) {
    fwrite(STDERR, "Native extension binary not found. Build it with:\n  cargo build --release -p laravel-rust-image-variants-ext\n");
    exit(1);
}

if (! is_file($benchBinary)) {
    fwrite(STDERR, "Direct Rust benchmark binary not found. Build it with:\n  cargo build --release -p laravel-rust-bridge-bench\n");
    exit(1);
}

$phpGd = runJsonCommand([
    PHP_BINARY,
    $root.'/benchmarks/run_php_bench.php',
    '--backend=php_gd',
    '--fixture='.$fixturePath,
    '--iterations='.(string) $iterations,
    '--warmup='.(string) $warmup,
    '--widths='.$widths,
    '--quality='.(string) $quality,
]);

$phpNative = runJsonCommand([
    PHP_BINARY,
    '-d',
    'extension='.$extensionPath,
    $root.'/benchmarks/run_php_bench.php',
    '--backend=php_native_ext',
    '--fixture='.$fixturePath,
    '--iterations='.(string) $iterations,
    '--warmup='.(string) $warmup,
    '--widths='.$widths,
    '--quality='.(string) $quality,
    '--effort='.(string) $effort,
]);

$directCmd = [
    $benchBinary,
    '--fixture',
    $fixturePath,
    '--iterations',
    (string) $iterations,
    '--warmup',
    (string) $warmup,
    '--widths',
    $widths,
    '--quality',
    (string) $quality,
    '--effort',
    (string) $effort,
];
if ($profile) {
    $directCmd[] = '--profile';
}
$directRust = runJsonCommand($directCmd);

// Verify identical output dimensions across all three tiers.
assertSameDimensions($phpGd['variants'], $phpNative['variants'], 'php_gd vs php_native_ext');
assertSameDimensions($phpNative['variants'], $directRust['variants'], 'php_native_ext vs direct_rust');

$appGainMeanSpeedup = $phpGd['mean_wall_ms'] / max(0.0001, $phpNative['mean_wall_ms']);
$appGainP95Speedup = $phpGd['p95_wall_ms'] / max(0.0001, $phpNative['p95_wall_ms']);
$appGainCpuSpeedup = $phpGd['cpu_per_iter_ms'] / max(0.0001, $phpNative['cpu_per_iter_ms']);
$appSavedMeanMs = $phpGd['mean_wall_ms'] - $phpNative['mean_wall_ms'];

$overheadMeanMs = $phpNative['mean_wall_ms'] - $directRust['mean_wall_ms'];
$overheadMeanPct = ($overheadMeanMs / max(0.0001, $directRust['mean_wall_ms'])) * 100.0;
$overheadP95Ms = $phpNative['p95_wall_ms'] - $directRust['p95_wall_ms'];
$overheadCpuMs = $phpNative['cpu_per_iter_ms'] - $directRust['cpu_per_iter_ms'];

$summary = [
    'measured_at' => gmdate('c'),
    'php_version' => PHP_VERSION,
    'os' => PHP_OS_FAMILY.' '.php_uname('m'),
    'fixture' => [
        'path' => 'benchmarks/fixtures/screenshot-1920x1080.png',
        'bytes' => $phpGd['fixture_bytes'],
        'dimensions' => sprintf('%dx%d', $phpGd['source_width'], $phpGd['source_height']),
        'target_widths' => $widths,
        'quality' => $quality,
        'rust_effort' => $effort,
    ],
    'iterations' => $iterations,
    'warmup' => $warmup,
    'tiers' => [
        'php_gd' => $phpGd,
        'php_native_ext' => $phpNative,
        'direct_rust' => $directRust,
    ],
    'application_level_gain' => [
        'mean_wall_speedup_x' => round($appGainMeanSpeedup, 3),
        'p95_wall_speedup_x' => round($appGainP95Speedup, 3),
        'cpu_speedup_x' => round($appGainCpuSpeedup, 3),
        'mean_wall_saved_ms' => round($appSavedMeanMs, 3),
    ],
    'integration_overhead_vs_direct_rust' => [
        'mean_wall_delta_ms' => round($overheadMeanMs, 3),
        'mean_wall_overhead_pct' => round($overheadMeanPct, 2),
        'p95_wall_delta_ms' => round($overheadP95Ms, 3),
        'cpu_per_iter_delta_ms' => round($overheadCpuMs, 3),
    ],
];

if ($jsonOut !== null && $jsonOut !== '') {
    $outDir = dirname($jsonOut);
    if (! is_dir($outDir)) {
        mkdir($outDir, 0755, true);
    }
    file_put_contents($jsonOut, json_encode($summary, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
}

echo "\n=== Laravel Rust Bridge Three-Tier WebP Benchmark ===\n";
echo sprintf(
    "Fixture: %dx%d PNG (%s bytes) | Widths: [%s] | Quality: %d | Rust effort: %d | Iterations: %d (warmup %d)\n\n",
    $phpGd['source_width'],
    $phpGd['source_height'],
    number_format((int) $phpGd['fixture_bytes']),
    $widths,
    $quality,
    $effort,
    $iterations,
    $warmup,
);

echo sprintf(
    "%-22s %11s %11s %11s %12s %12s\n",
    'Tier',
    'Mean (ms)',
    'Median (ms)',
    'p95 (ms)',
    'Total (ms)',
    'CPU/it (ms)',
);
echo str_repeat('-', 84)."\n";

foreach (['PHP GD (fallback)' => $phpGd, 'PHP -> ext-php-rs' => $phpNative, 'Direct Rust core' => $directRust] as $label => $tier) {
    echo sprintf(
        "%-22s %11.3f %11.3f %11.3f %12.2f %12.3f\n",
        $label,
        $tier['mean_wall_ms'],
        $tier['median_wall_ms'],
        $tier['p95_wall_ms'],
        $tier['total_wall_ms'],
        $tier['cpu_per_iter_ms'],
    );
}

echo "\nApplication-level gain (PHP GD -> PHP + ext-php-rs):\n";
echo sprintf(
    "  Mean wall speedup: %.2fx (%.3f ms saved per call)\n  p95 wall speedup:  %.2fx\n  CPU speedup:       %.2fx\n",
    $appGainMeanSpeedup,
    $appSavedMeanMs,
    $appGainP95Speedup,
    $appGainCpuSpeedup,
);

echo "\nIntegration overhead (PHP + ext-php-rs vs Direct Rust core):\n";
echo sprintf(
    "  Mean wall delta:   %+.3f ms (%+.2f%%)\n  p95 wall delta:    %+.3f ms\n  CPU/iter delta:    %+.3f ms\n\n",
    $overheadMeanMs,
    $overheadMeanPct,
    $overheadP95Ms,
    $overheadCpuMs,
);

function detectExtensionBinary(string $root): ?string
{
    $candidates = [
        $root.'/target/release/liblaravel_rust_image_variants.so',
        $root.'/target/release/liblaravel_rust_image_variants.dylib',
    ];

    foreach ($candidates as $candidate) {
        if (is_file($candidate)) {
            return $candidate;
        }
    }

    return null;
}

/**
 * @param  list<string>  $command
 */
function runPassthrough(array $command): int
{
    $proc = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (! is_resource($proc)) {
        return 1;
    }

    return proc_close($proc);
}

/**
 * @param  list<string>  $command
 * @return array<string, mixed>
 */
function runJsonCommand(array $command): array
{
    $proc = proc_open($command, [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ], $pipes);

    if (! is_resource($proc)) {
        fwrite(STDERR, 'Failed to spawn process: '.implode(' ', $command)."\n");
        exit(1);
    }

    fclose($pipes[0]);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);

    $exit = proc_close($proc);
    if ($exit !== 0 || ! is_string($stdout)) {
        fwrite(STDERR, sprintf("Command failed (exit %d): %s\n%s\n", $exit, implode(' ', $command), (string) $stderr));
        exit(1);
    }

    /** @var array<string, mixed> $decoded */
    $decoded = json_decode($stdout, true, 512, JSON_THROW_ON_ERROR);

    return $decoded;
}

/**
 * @param  list<array{width: int, height: int, size_bytes: int}>  $left
 * @param  list<array{width: int, height: int, size_bytes: int}>  $right
 */
function assertSameDimensions(array $left, array $right, string $label): void
{
    if (count($left) !== count($right)) {
        fwrite(STDERR, "Variant count mismatch in {$label}.\n");
        exit(1);
    }

    foreach ($left as $idx => $a) {
        $b = $right[$idx];
        if ($a['width'] !== $b['width'] || $a['height'] !== $b['height']) {
            fwrite(STDERR, sprintf(
                "Dimension mismatch in %s: %dx%d vs %dx%d\n",
                $label,
                $a['width'],
                $a['height'],
                $b['width'],
                $b['height'],
            ));
            exit(1);
        }
    }
}
