<?php

namespace Tests\Feature;

use App\Services\SvgSanitizer;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Tests\TestCase;

/**
 * SVG upload sanitization (stored-XSS closure).
 *
 * Uploaded SVGs land on the public disk and are served from the site's own
 * domain, so active content must be stripped before storage. Every SVG
 * upload path (media library, URL import, site logo/favicon) funnels
 * through the upload_file() helper, which is what these tests exercise,
 * plus the sanitizer itself.
 */
class SvgUploadSanitizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    private function maliciousSvg(): string
    {
        return <<<'SVG'
        <?xml version="1.0" encoding="UTF-8"?>
        <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 100 100" onload="alert('xss')">
          <script>alert('xss')</script>
          <style>@import url('https://evil.example/x.css'); .a { fill: red; }</style>
          <rect width="100" height="100" fill="#123456" onclick="alert('xss')"/>
          <a xlink:href="javascript:alert('xss')"><text x="10" y="20">klik</text></a>
          <a href="https://example.com/promo"><circle cx="50" cy="50" r="10"/></a>
          <foreignObject width="100" height="100"><body xmlns="http://www.w3.org/1999/xhtml"><script>alert('xss')</script></body></foreignObject>
          <image href="https://evil.example/track.png" width="10" height="10"/>
          <animate attributeName="href" values="javascript:alert('xss')"/>
          <path d="M0 0 L10 10" style="fill: url(https://evil.example/x.svg#p)"/>
        </svg>
        SVG;
    }

    private function legitimateLogoSvg(): string
    {
        return <<<'SVG'
        <?xml version="1.0" encoding="UTF-8"?>
        <svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" viewBox="0 0 200 60" role="img">
          <title>Logo</title>
          <defs>
            <linearGradient id="brand" x1="0" y1="0" x2="1" y2="1">
              <stop offset="0" stop-color="#0ea5e9"/>
              <stop offset="1" stop-color="#1e3a8a"/>
            </linearGradient>
            <path id="mark" d="M10 50 L30 10 L50 50 Z"/>
          </defs>
          <style>.word { font-family: sans-serif; font-size: 20px; fill: #111827; }</style>
          <use xlink:href="#mark" fill="url(#brand)"/>
          <text class="word" x="60" y="38">Artivo</text>
          <a href="https://example.com"><rect x="0" y="0" width="200" height="60" fill="transparent"/></a>
        </svg>
        SVG;
    }

    public function test_uploaded_svg_is_stored_without_active_content(): void
    {
        $file = UploadedFile::fake()->createWithContent('logo.svg', $this->maliciousSvg());

        $result = upload_file($file, [
            'base_folder' => 'Settings',
            'sub_folders' => ['logo'],
            'name_prefix' => 'Settings',
            'name_category' => 'logo',
        ]);

        $stored = Storage::disk('public')->get($result['path']);

        $this->assertStringContainsString('<svg', $stored);
        $this->assertStringContainsString('<rect', $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertStringNotContainsString('onload', $stored);
        $this->assertStringNotContainsString('onclick', $stored);
        $this->assertStringNotContainsString('javascript:', $stored);
        $this->assertStringNotContainsString('foreignObject', $stored);
        $this->assertStringNotContainsString('@import', $stored);
        $this->assertStringNotContainsString('evil.example', $stored);
        $this->assertStringNotContainsString('<animate', $stored);
        // A legitimate https link survives.
        $this->assertStringContainsString('https://example.com/promo', $stored);
    }

    public function test_legitimate_logo_svg_is_preserved(): void
    {
        $file = UploadedFile::fake()->createWithContent('logo.svg', $this->legitimateLogoSvg());

        $result = upload_file($file, [
            'base_folder' => 'Settings',
            'sub_folders' => ['logo'],
            'name_prefix' => 'Settings',
            'name_category' => 'logo',
        ]);

        $stored = Storage::disk('public')->get($result['path']);

        $this->assertStringContainsString('linearGradient', $stored);
        $this->assertStringContainsString('url(#brand)', $stored);
        $this->assertStringContainsString('#mark', $stored);
        $this->assertStringContainsString('Artivo', $stored);
        $this->assertStringContainsString('.word', $stored);
        $this->assertStringContainsString('https://example.com', $stored);
    }

    public function test_invalid_svg_upload_is_rejected_and_nothing_is_stored(): void
    {
        $file = UploadedFile::fake()->createWithContent('logo.svg', '<html><body>bukan svg</body></html>');

        try {
            upload_file($file, ['base_folder' => 'Settings']);
            $this->fail('Invalid SVG must be rejected');
        } catch (InvalidArgumentException) {
            $this->assertSame([], Storage::disk('public')->allFiles());
        }
    }

    public function test_svg_with_entity_declaration_is_rejected(): void
    {
        $svg = <<<'SVG'
        <?xml version="1.0"?>
        <!DOCTYPE svg [ <!ENTITY xxe SYSTEM "file:///etc/passwd"> ]>
        <svg xmlns="http://www.w3.org/2000/svg"><text>&xxe;</text></svg>
        SVG;

        $this->expectException(InvalidArgumentException::class);

        SvgSanitizer::sanitize($svg);
    }

    public function test_sanitizer_keeps_internal_paint_references_and_embedded_raster(): void
    {
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10">'
            .'<rect width="10" height="10" fill="url(#grad)"/>'
            .'<image href="data:image/png;base64,iVBORw0KGgo=" width="10" height="10"/>'
            .'</svg>';

        $clean = SvgSanitizer::sanitize($svg);

        $this->assertStringContainsString('url(#grad)', $clean);
        $this->assertStringContainsString('data:image/png;base64,', $clean);
    }

    public function test_non_svg_upload_is_stored_unchanged(): void
    {
        $contents = "%PDF-1.4\n%fake-pdf-body\n";
        $file = UploadedFile::fake()->createWithContent('brosur.pdf', $contents);

        $result = upload_file($file, ['base_folder' => 'Media']);

        $this->assertSame('pdf', $result['extension']);
        $this->assertSame($contents, Storage::disk('public')->get($result['path']));
    }
}
