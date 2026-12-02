<?php

declare(strict_types=1);

use App\Jobs\ProcessProductScreenshotJob;
use Illuminate\Support\Facades\Storage;
use Olgun\RustBridge\Examples\ImageVariants\Contracts\ImageVariantGenerator;
use Olgun\RustBridge\Examples\ImageVariants\ImageVariantsServiceProvider;
use Olgun\RustBridge\Examples\LaravelHttp\Contracts\ConcurrentHttpClient;
use Olgun\RustBridge\Exceptions\NativeExtensionException;
use Olgun\RustBridge\Facades\RustBridge;
use Olgun\RustBridge\Native\NativeExtensionDetector;
use Olgun\RustBridge\RustBridgeServiceProvider;
use Olgun\RustBridge\Sidecar\SidecarTransport;
use Olgun\RustBridge\Tests\Support\ProcessHelper;

function exampleScreenshotPng(int $width = 1920, int $height = 1080): string
{
    $img = imagecreatetruecolor($width, $height);
    $bg = imagecolorallocate($img, 15, 23, 42);
    $accent = imagecolorallocate($img, 56, 189, 248);
    imagefilledrectangle($img, 0, 0, $width - 1, $height - 1, $bg);
    imagefilledrectangle($img, 120, 120, $width - 120, $height - 120, $accent);

    ob_start();
    imagepng($img);
    $bytes = ob_get_clean();
    unset($img);

    return (string) $bytes;
}

it('registers RustBridgeServiceProvider via Composer package discovery in Laravel 13', function (): void {
    expect($this->app->getLoadedProviders())
        ->toHaveKey(RustBridgeServiceProvider::class)
        ->and($this->app->bound(ImageVariantGenerator::class))->toBeTrue()
        ->and($this->app->bound(ConcurrentHttpClient::class))->toBeTrue();
});

it('handles HTTP controller DI with PHP fallback when native backend is disabled', function (): void {
    config()->set('rust_bridge.native.backend', 'php');

    $response = $this->call(
        method: 'POST',
        uri: '/api/screenshots/variants',
        server: ['CONTENT_TYPE' => 'image/png'],
        content: exampleScreenshotPng(),
    );

    $response->assertOk()
        ->assertJsonPath('backend', 'php-gd')
        ->assertJsonPath('source_width', 1920)
        ->assertJsonPath('source_height', 1080)
        ->assertJsonPath('variants.768.height', 432)
        ->assertJsonPath('variants.960.height', 540)
        ->assertJsonPath('variants.1536.height', 864)
        ->assertJsonPath('variants.768.is_webp', true);
});

it('handles HTTP controller DI with native Rust extension when loaded', function (): void {
    if (! extension_loaded(ImageVariantsServiceProvider::EXTENSION_NAME)) {
        $this->markTestSkipped('Run with `-d extension=...` to test native extension mode.');
    }

    config()->set('rust_bridge.native.backend', 'auto');

    $response = $this->call(
        method: 'POST',
        uri: '/api/screenshots/variants',
        server: ['CONTENT_TYPE' => 'image/png'],
        content: exampleScreenshotPng(),
    );

    $response->assertOk()
        ->assertJsonPath('backend', 'native')
        ->assertJsonPath('extension_version', '0.3.1')
        ->assertJsonPath('variants.768.height', 432)
        ->assertJsonPath('variants.960.height', 540)
        ->assertJsonPath('variants.1536.height', 864);
});

it('reports missing extension clearly when native mode is required', function (): void {
    RustBridge::overrideDetector(
        ImageVariantsServiceProvider::EXTENSION_NAME,
        NativeExtensionDetector::fromSpec(
            spec: ImageVariantsServiceProvider::extensionSpec(),
            extensionLoadedProbe: fn (): bool => false,
        ),
    );
    config()->set('rust_bridge.native.backend', 'native');

    expect(fn () => $this->app->make(ImageVariantGenerator::class))
        ->toThrow(NativeExtensionException::class, 'is not loaded in PHP');
});

it('runs an existing-style Horizon job through Laravel DI', function (): void {
    Storage::fake('local');
    Storage::disk('local')->put('uploads/product-99.png', exampleScreenshotPng());

    dispatch_sync(new ProcessProductScreenshotJob(
        productId: 'prod-99',
        sourcePath: 'uploads/product-99.png',
        outputPrefix: 'renders',
        disk: 'local',
    ));

    foreach ([768, 960, 1536] as $width) {
        expect(Storage::disk('local')->exists("renders/prod-99-{$width}.webp"))->toBeTrue();
    }
});

it('calls the first-party laravel-rust HTTP client end-to-end through a Laravel controller', function (): void {
    $packageRoot = dirname(__DIR__, 4);
    $sidecarBinary = $packageRoot.'/target/release/laravel-rust-http-sidecar';
    require_once $packageRoot.'/tests/Support/ProcessHelper.php';

    if (! is_file($sidecarBinary)) {
        $this->markTestSkipped('Build the sidecar first.');
    }

    $httpServer = ProcessHelper::startAndWaitReady([
        PHP_BINARY,
        $packageRoot.'/tests/Support/local_http_server.php',
    ]);
    $sidecar = ProcessHelper::startAndWaitReady([
        $sidecarBinary,
        '--listen',
        'tcp://127.0.0.1:0',
    ]);

    try {
        config()->set('rust_bridge.sidecar.endpoint', $sidecar->readyEndpoint);
        $this->app->forgetInstance(SidecarTransport::class);
        $this->app->forgetInstance(ConcurrentHttpClient::class);

        $baseUrl = $httpServer->readyEndpoint;
        $response = $this->postJson('/api/aggregate', [
            'targets' => [
                ['key' => 'catalog', 'url' => "{$baseUrl}/delay/75/catalog"],
                ['key' => 'pricing', 'url' => "{$baseUrl}/delay/75/pricing"],
                ['key' => 'inventory', 'url' => "{$baseUrl}/delay/75/inventory"],
            ],
        ]);

        $response->assertOk()
            ->assertJsonPath('crate_version', '0.1.4')
            ->assertJsonPath('responses.catalog.status', 200)
            ->assertJsonPath('responses.pricing.status', 200)
            ->assertJsonPath('responses.inventory.status', 200);

        expect($response->json('total_duration_ms'))->toBeLessThan(210.0);
    } finally {
        $sidecar->stop();
        $httpServer->stop();
    }
});

it('keeps APP_KEY empty in public example-app template and config', function (): void {
    $envExample = (string) file_get_contents(base_path('.env.example'));
    $appConfig = (string) file_get_contents(base_path('config/app.php'));

    expect($envExample)->toContain("APP_KEY=\n")
        ->and($envExample)->not->toContain('base64:')
        ->and($appConfig)->not->toContain('base64:');
});
