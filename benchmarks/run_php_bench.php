<?php

declare(strict_types=1);

/**
 * Benchmarks either `php_gd` or `php_native_ext` using identical fixture bytes, widths,
 * and WebP quality, reporting wall-clock latency, p95 latency, and CPU time via getrusage().
 */

use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\Native\NativeImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\Php\GdImageVariantGenerator;
use Olgun\RustBridge\Native\NativeExtensionDetector;

require dirname(__DIR__).'/vendor/autoload.php';

$options = getopt('', ['backend:', 'fixture:', 'iterations::', 'warmup::', 'widths::', 'quality::', 'effort::']);

$backend = (string) ($options['backend'] ?? '');
$fixture = (string) ($options['fixture'] ?? '');
$iterations = max(1, (int) ($options['iterations'] ?? 20));
$warmup = max(0, (int) ($options['warmup'] ?? 3));
$quality = (int) ($options['quality'] ?? 80);
$effort = (int) ($options['effort'] ?? 4);
$widthsRaw = (string) ($options['widths'] ?? '768,960,1536');
$widths = array_values(array_map(static fn (string $w): int => (int) trim($w), explode(',', $widthsRaw)));

if (! in_array($backend, ['php_gd', 'php_native_ext'], true) || $fixture === '' || ! is_file($fixture)) {
    fwrite(STDERR, "Usage: php benchmarks/run_php_bench.php --backend=php_gd|php_native_ext --fixture=<path> [--iterations=20] [--warmup=3] [--widths=768,960,1536] [--quality=80]\n");
    exit(2);
}

$bytes = file_get_contents($fixture);
if (! is_string($bytes) || $bytes === '') {
    fwrite(STDERR, "Failed to read fixture: {$fixture}\n");
    exit(1);
}

/** @var ImageVariantGenerator $generator */
$generator = match ($backend) {
    'php_gd' => new GdImageVariantGenerator,
    'php_native_ext' => new NativeImageVariantGenerator(
        NativeExtensionDetector::fromSpec(ImageVariantsServiceProvider::extensionSpec())
    ),
};

for ($i = 0; $i < $warmup; $i++) {
    $generator->generateWebpVariants($bytes, $widths, $quality, $effort);
}

/** @return array{0: float, 1: float} */
$readCpuMs = static function (): array {
    $ru = getrusage();
    $userMs = ($ru['ru_utime.tv_sec'] * 1000.0) + ($ru['ru_utime.tv_usec'] / 1000.0);
    $sysMs = ($ru['ru_stime.tv_sec'] * 1000.0) + ($ru['ru_stime.tv_usec'] / 1000.0);

    return [$userMs, $sysMs];
};

$percentile = static function (array $sorted, float $pct): float {
    $count = count($sorted);
    if ($count === 0) {
        return 0.0;
    }
    $rank = (int) ceil(($pct / 100.0) * $count);
    $index = min($count - 1, max(0, $rank - 1));

    return (float) $sorted[$index];
};

$samplesMs = [];
$lastBatch = null;

[$cpuUserStart, $cpuSysStart] = $readCpuMs();
$totalStartNs = hrtime(true);

for ($i = 0; $i < $iterations; $i++) {
    $iterStartNs = hrtime(true);
    $lastBatch = $generator->generateWebpVariants($bytes, $widths, $quality, $effort);
    $samplesMs[] = (hrtime(true) - $iterStartNs) / 1_000_000.0;
}

$totalWallMs = (hrtime(true) - $totalStartNs) / 1_000_000.0;
[$cpuUserEnd, $cpuSysEnd] = $readCpuMs();

sort($samplesMs);

$variantsSummary = [];
foreach ($lastBatch->variants as $variant) {
    $variantsSummary[] = [
        'width' => $variant->width,
        'height' => $variant->height,
        'size_bytes' => $variant->sizeBytes,
    ];
}

$cpuUserMs = max(0.0, $cpuUserEnd - $cpuUserStart);
$cpuSysMs = max(0.0, $cpuSysEnd - $cpuSysStart);
$cpuTotalMs = $cpuUserMs + $cpuSysMs;

$report = [
    'tier' => $backend,
    'backend' => $lastBatch->backend,
    'extension_version' => $lastBatch->extensionVersion,
    'php_version' => PHP_VERSION,
    'iterations' => $iterations,
    'warmup' => $warmup,
    'fixture_bytes' => strlen($bytes),
    'source_width' => $lastBatch->sourceWidth,
    'source_height' => $lastBatch->sourceHeight,
    'quality' => $quality,
    'effort' => $effort,
    'variants' => $variantsSummary,
    'total_wall_ms' => $totalWallMs,
    'mean_wall_ms' => array_sum($samplesMs) / count($samplesMs),
    'median_wall_ms' => $percentile($samplesMs, 50.0),
    'p95_wall_ms' => $percentile($samplesMs, 95.0),
    'min_wall_ms' => $samplesMs[0],
    'max_wall_ms' => $samplesMs[count($samplesMs) - 1],
    'cpu_user_ms' => $cpuUserMs,
    'cpu_sys_ms' => $cpuSysMs,
    'cpu_total_ms' => $cpuTotalMs,
    'cpu_per_iter_ms' => $cpuTotalMs / $iterations,
];

echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n";
