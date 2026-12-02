<?php

declare(strict_types=1);

namespace Olgun\RustBridge\Tests;

use Olgun\RustBridge\Examples\AsyncFanout\AsyncFanoutServiceProvider;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\LaravelHttp\LaravelHttpServiceProvider;
use Olgun\RustBridge\RustBridgeServiceProvider;
use Orchestra\Testbench\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    /**
     * @return list<class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            RustBridgeServiceProvider::class,
            ImageVariantsServiceProvider::class,
            LaravelHttpServiceProvider::class,
            AsyncFanoutServiceProvider::class,
        ];
    }

    protected function syntheticPng(int $width = 1920, int $height = 1080): string
    {
        $img = imagecreatetruecolor($width, $height);
        $bg = imagecolorallocate($img, 30, 58, 138);
        $fg = imagecolorallocate($img, 248, 250, 252);
        imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);
        imagefilledrectangle($img, 40, 40, max(41, $width - 40), max(41, $height - 40), $fg);

        ob_start();
        imagepng($img);
        $bytes = ob_get_clean();
        unset($img);

        return (string) $bytes;
    }
}
