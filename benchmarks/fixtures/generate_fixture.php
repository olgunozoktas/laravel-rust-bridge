<?php

declare(strict_types=1);

/**
 * Generates a deterministic 1920x1080 screenshot-like PNG fixture for benchmarking
 * PHP GD, PHP -> ext-php-rs, and Direct Rust core on identical input bytes.
 */
$outputPath = $argv[1] ?? __DIR__.'/screenshot-1920x1080.png';
$width = 1920;
$height = 1080;

if (! extension_loaded('gd')) {
    fwrite(STDERR, "ext-gd is required to generate the PNG fixture.\n");
    exit(1);
}

$img = imagecreatetruecolor($width, $height);
if ($img === false) {
    fwrite(STDERR, "Failed to allocate GD image.\n");
    exit(1);
}

// Background gradient simulating an application dashboard screenshot.
for ($y = 0; $y < $height; $y++) {
    $t = $y / ($height - 1);
    $r = (int) round(15 + $t * 25);
    $g = (int) round(23 + $t * 32);
    $b = (int) round(42 + $t * 48);
    $lineColor = imagecolorallocate($img, $r, $g, $b);
    imageline($img, 0, $y, $width - 1, $y, $lineColor);
}

// Sidebar panel.
$sidebar = imagecolorallocate($img, 17, 24, 39);
imagefilledrectangle($img, 0, 0, 260, $height - 1, $sidebar);

// Top navigation bar.
$topbar = imagecolorallocate($img, 30, 41, 59);
imagefilledrectangle($img, 261, 0, $width - 1, 72, $topbar);

// Metric cards with subtle variation and chart-like high-frequency detail.
$cardBg = imagecolorallocate($img, 248, 250, 252);
$cardBorder = imagecolorallocate($img, 203, 213, 225);
$accentBlue = imagecolorallocate($img, 37, 99, 235);
$accentEmerald = imagecolorallocate($img, 16, 185, 129);
$accentAmber = imagecolorallocate($img, 245, 158, 11);
$textDark = imagecolorallocate($img, 15, 23, 42);
$textMuted = imagecolorallocate($img, 100, 116, 139);

for ($col = 0; $col < 3; $col++) {
    $x1 = 300 + ($col * 520);
    $y1 = 108;
    $x2 = $x1 + 480;
    $y2 = 310;
    imagefilledrectangle($img, $x1, $y1, $x2, $y2, $cardBg);
    imagerectangle($img, $x1, $y1, $x2, $y2, $cardBorder);
    imagestring($img, 5, $x1 + 24, $y1 + 24, sprintf('Cluster Metric #%d', $col + 1), $textDark);
    imagestring($img, 3, $x1 + 24, $y1 + 56, 'Throughput & p95 latency snapshot (1920x1080)', $textMuted);

    // Sparkline bars.
    for ($bar = 0; $bar < 36; $bar++) {
        $bx = $x1 + 24 + ($bar * 12);
        $bh = 20 + ((($bar * 37 + $col * 19) % 90));
        $barColor = match ($col) {
            0 => $accentBlue,
            1 => $accentEmerald,
            default => $accentAmber,
        };
        imagefilledrectangle($img, $bx, $y2 - 24 - $bh, $bx + 8, $y2 - 24, $barColor);
    }
}

// Main content hero chart card + pseudo-photographic gradient tile so WebP lossy encoder works hard.
imagefilledrectangle($img, 300, 345, 1820, 1030, $cardBg);
imagerectangle($img, 300, 345, 1820, 1030, $cardBorder);

// Deterministic textured region (simulates embedded screenshot thumbnail / hero graphic).
$seed = 1337;
for ($y = 390; $y < 760; $y += 2) {
    for ($x = 340; $x < 1120; $x += 2) {
        $seed = ($seed * 1103515245 + 12345) & 0x7FFFFFFF;
        $noise = ($seed >> 16) & 0x1F;
        $r = min(255, (int) ((($x - 340) * 200) / 780) + $noise);
        $g = min(255, (int) ((($y - 390) * 200) / 370) + $noise);
        $b = min(255, (int) ((($x ^ $y) & 0x7F) + $noise));
        $color = imagecolorallocate($img, $r, $g, $b);
        imagefilledrectangle($img, $x, $y, $x + 1, $y + 1, $color);
    }
}

// Table rows on the right side of the dashboard.
for ($row = 0; $row < 14; $row++) {
    $ry = 400 + ($row * 42);
    $rowColor = ($row % 2 === 0) ? imagecolorallocate($img, 241, 245, 249) : $cardBg;
    imagefilledrectangle($img, 1150, $ry, 1785, $ry + 34, $rowColor);
    imagestring($img, 3, 1168, $ry + 10, sprintf('job-%04d   processed   768/960/1536   webp   %dms', $row + 1, 14 + $row * 3), $textDark);
}

$dir = dirname($outputPath);
if (! is_dir($dir)) {
    mkdir($dir, 0755, true);
}

imagepng($img, $outputPath, 6);
unset($img);

echo sprintf("Wrote fixture %s (%d bytes, %dx%d)\n", $outputPath, filesize($outputPath), $width, $height);
