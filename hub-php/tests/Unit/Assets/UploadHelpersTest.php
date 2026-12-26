<?php

namespace Tests\Unit\Assets;

use App\Domain\Assets\AuthDiscovery;
use App\Domain\Assets\SourceConflict;
use App\Domain\Assets\UploadIp;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Ported from `lib/assets/uploadIp.test.ts`, `hash.test.ts`,
 * `sourceConflict.test.ts`, `vocabularyDigest.test.ts` and
 * `lib/maps/catalogDigest.test.ts`.
 */
class UploadHelpersTest extends TestCase
{
    private function request(array $headers): Request
    {
        $server = [];
        foreach ($headers as $name => $value) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
        }

        return Request::create('/', 'POST', server: $server);
    }

    public function test_client_ip(): void
    {
        // The socket address, whatever the uploader puts in the headers.
        $spoofed = $this->request(['x-real-ip' => '198.51.100.1', 'x-forwarded-for' => '198.51.100.2']);
        $spoofed->server->set('REMOTE_ADDR', '203.0.113.7');
        $this->assertSame('203.0.113.7', UploadIp::clientIp($spoofed));

        $unknown = $this->request(['x-real-ip' => '203.0.113.7']);
        $unknown->server->set('REMOTE_ADDR', '');
        $this->assertNull(UploadIp::clientIp($unknown));
    }

    public function test_what_counts_as_an_address(): void
    {
        $this->assertTrue(UploadIp::isIpAddress('203.0.113.7'));
        $this->assertTrue(UploadIp::isIpAddress('2001:db8::1'));
        $this->assertTrue(UploadIp::isIpAddress('::1'));
        $this->assertFalse(UploadIp::isIpAddress('203.0.113.999'));
        $this->assertFalse(UploadIp::isIpAddress('203.0.113'));
        $this->assertFalse(UploadIp::isIpAddress(''));
        $this->assertFalse(UploadIp::isIpAddress("'; delete from asset_upload_ip"));
        $this->assertFalse(UploadIp::isIpAddress("203.0.113.7\n"));
    }

    private function held(array $over = []): array
    {
        return [...['id' => 'held', 'source_hash' => 'raw-old', 'source_archive' => 'byar_1.1.sdz', 'uploaded_by' => 'u', 'moderation' => 'approved'], ...$over];
    }

    private function declared(): array
    {
        return ['sourceHash' => 'raw-new', 'sourceArchive' => 'byar_1.2.sdz'];
    }

    public function test_source_conflicts(): void
    {
        $this->assertNull(SourceConflict::detect($this->held(), $this->declared(), 'u'));
        $this->assertNull(SourceConflict::detect($this->held(['source_archive' => 'byar_1.2.sdz', 'source_hash' => 'raw-new']), $this->declared(), 'u'));
        $this->assertSame([
            'assetId' => 'held', 'sourceArchive' => 'byar_1.2.sdz', 'heldSourceHash' => 'raw-old', 'reportedSourceHash' => 'raw-new', 'reportedBy' => 'stranger',
        ], SourceConflict::detect($this->held(['source_archive' => 'byar_1.2.sdz']), $this->declared(), 'stranger'));
        $this->assertNotNull(SourceConflict::detect($this->held(['source_archive' => 'byar_1.2.sdz', 'moderation' => 'pending']), $this->declared(), 'stranger'));
        $this->assertNull(SourceConflict::detect($this->held(['source_archive' => 'byar_1.2.sdz', 'moderation' => 'rejected']), $this->declared(), 'stranger'));
        // The uploader sending new bytes for their own picture is a re-upload, not a second opinion.
        $this->assertNull(SourceConflict::detect($this->held(['source_archive' => 'byar_1.2.sdz']), $this->declared(), 'u'));
    }

    /** The served digests must equal what `scripts/sync-vendor.ts` recorded for the same vendored bytes. */
    public function test_the_digests_are_the_sha256_of_the_vendored_bytes(): void
    {
        $assets = json_decode((string) file_get_contents(resource_path('vendor/asset-vocabulary.source.json')), true);
        $maps = json_decode((string) file_get_contents(resource_path('vendor/map-catalog.source.json')), true);

        $this->assertSame('sha256:'.$assets['sha256']['asset-vocabulary.json'], AuthDiscovery::digest('asset-vocabulary.json'));
        $this->assertSame('sha256:'.$maps['sha256']['map-catalog.json'], AuthDiscovery::digest('map-catalog.json'));
    }
}
