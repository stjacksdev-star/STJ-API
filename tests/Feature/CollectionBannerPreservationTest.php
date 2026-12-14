<?php

namespace Tests\Feature;

use App\Services\Dashboard\CollectionAssetService;
use App\Services\Media\ImageOptimizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use ReflectionMethod;
use Tests\TestCase;

class CollectionBannerPreservationTest extends TestCase
{
    public function test_standard_desktop_banner_keeps_its_original_dimensions(): void
    {
        Storage::fake('spaces');
        config()->set('filesystems.disks.spaces.key', 'test-key');
        config()->set('filesystems.disks.spaces.secret', 'test-secret');
        config()->set('filesystems.disks.spaces.bucket', 'test-bucket');
        config()->set('filesystems.disks.spaces.endpoint', 'https://spaces.example.test');
        config()->set('filesystems.disks.spaces.url', 'https://cdn.example.test');

        $optimizer = $this->createMock(ImageOptimizer::class);
        $optimizer->expects($this->never())->method('optimize');
        $service = new CollectionAssetService($optimizer);
        $image = UploadedFile::fake()->image('collection-banner.jpg', 1466, 320);

        $storeImage = new ReflectionMethod($service, 'storeImage');
        $url = $storeImage->invoke($service, $image, 'BANNER', 'sv', 243, 'desktop');
        $path = str_replace('https://cdn.example.test/', '', $url);

        Storage::disk('spaces')->assertExists($path);
        $dimensions = getimagesize(Storage::disk('spaces')->path($path));

        $this->assertIsArray($dimensions);
        $this->assertSame(1466, $dimensions[0]);
        $this->assertSame(320, $dimensions[1]);
        $this->assertStringStartsWith('banner/sv/243-desktop-', $path);
    }
}
