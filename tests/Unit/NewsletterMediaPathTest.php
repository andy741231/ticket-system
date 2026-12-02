<?php

namespace Tests\Unit;

use App\Services\Newsletter\MediaPath;
use Tests\TestCase;

class NewsletterMediaPathTest extends TestCase
{
    public function test_from_url_is_host_agnostic(): void
    {
        $p = 'images/newsletters/library/2026-12/team.jpg';
        $this->assertSame($p, MediaPath::fromUrl("http://localhost:8000/storage/$p"));
        $this->assertSame($p, MediaPath::fromUrl("http://127.0.0.1:8123/storage/$p"));
        $this->assertSame($p, MediaPath::fromUrl("https://hub.uh.edu/storage/$p"));
        $this->assertSame($p, MediaPath::fromUrl("https://web.example.edu/hub/storage/$p"));
        $this->assertSame($p, MediaPath::fromUrl("/storage/$p"));
        $this->assertSame($p, MediaPath::fromUrl("storage/$p"));
        $this->assertSame($p, MediaPath::fromUrl("https://x/storage/$p?v=3#frag"));
        $this->assertSame('images/newsletters/campaign-3/my pic.jpg', MediaPath::fromUrl('https://x/storage/images/newsletters/campaign-3/my%20pic.jpg'));
    }

    public function test_from_url_rejects_unsafe_and_foreign_paths(): void
    {
        foreach ([
            'https://x/storage/images/newsletters/campaign-1/../library/2026-12/x.jpg',
            'https://x/storage/images/newsletters/campaign-1/%2e%2e/library/x.jpg',
            'https://x/storage/images/newsletters/campaign-1/%2E%2E%2Flibrary%2Fx.jpg',
            'https://x/storage/images/newsletters\\campaign-1\\x.jpg',
            'https://x/storage/images/newsletters/campaign-1%5Cx.jpg',
            'https://x/storage/images/newsletters//x.jpg',
            'https://x/storage/images/newsletters/./x.jpg',
            "https://x/storage/images/newsletters/x\0.jpg",
            'https://x/storage/images/newsletters/x%00.jpg',
            'https://x/storage/avatars/x.jpg',
            'https://x/storage/images/newsletters/',
            'https://x/images/newsletters/x.jpg',
            'data:image/png;base64,AAAA',
            '',
        ] as $url) {
            $this->assertNull(MediaPath::fromUrl($url), $url);
        }
    }

    public function test_normalize(): void
    {
        $this->assertSame('images/newsletters/a/b.png', MediaPath::normalize('images/newsletters/a/b.png'));
        $this->assertNull(MediaPath::normalize('/images/newsletters/a.png'));
        $this->assertNull(MediaPath::normalize('images/newsletters/../a.png'));
        $this->assertNull(MediaPath::normalize('images/other/a.png'));
    }

    public function test_from_local_url_only_maps_this_app(): void
    {
        config(['app.url' => 'http://localhost:8000']);
        $p = 'images/newsletters/library/2026-12/team.jpg';

        $this->assertSame($p, MediaPath::fromLocalUrl("http://localhost:8000/storage/$p"));
        $this->assertSame($p, MediaPath::fromLocalUrl("/storage/$p"));
        $this->assertSame($p, MediaPath::fromLocalUrl("https://hub.example.edu/hub/storage/$p", 'hub.example.edu'));
        $this->assertNull(MediaPath::fromLocalUrl("https://evil.example.com/storage/$p", 'hub.example.edu'));
        $this->assertNull(MediaPath::fromLocalUrl("http://localhost:9999/storage/$p"));
        $this->assertNull(MediaPath::fromLocalUrl("//evil.example.com/storage/$p"));
    }

    public function test_extract_all(): void
    {
        $json = json_encode([
            ['data' => ['src' => 'https://a/storage/images/newsletters/library/2026-12/a.jpg']],
            ['data' => ['src' => 'http://b:8000/storage/images/newsletters/library/2026-12/a.jpg']],
        ]);
        $this->assertStringContainsString('\/', $json);
        $html = '<div style="background-image: url(\'/storage/images/newsletters/campaign-2/bg.png\')"></div>'
            .'<div style="background:url(&quot;https://x/hub/storage/images/newsletters/logos/l%20o.png&quot;)"></div>'
            .'<img src="https://x/storage/images/newsletters/library/derived/1/abc.jpg?v=1">'
            .'<img src="https://x/storage/avatars/u.jpg">'
            .'<img src="https://x/storage/images/newsletters/a/../b.jpg">';

        $paths = MediaPath::extractAll($json."\n".$html);
        sort($paths);
        $this->assertSame([
            'images/newsletters/campaign-2/bg.png',
            'images/newsletters/library/2026-12/a.jpg',
            'images/newsletters/library/derived/1/abc.jpg',
            'images/newsletters/logos/l o.png',
        ], $paths);
    }

    public function test_rewrite_paths(): void
    {
        $map = ['images/newsletters/tmp/k/x.jpg' => 'images/newsletters/campaign-9/x.jpg'];

        $html = '<img src="https://a/storage/images/newsletters/tmp/k/x.jpg"><img src="/hub/storage/images/newsletters/tmp/k/x.jpg.webp">'
            ."<i style=\"background:url('http://b:1/storage/images/newsletters/tmp/k/x.jpg')\"></i>";
        $out = MediaPath::rewritePaths($html, $map);
        $this->assertSame(
            '<img src="https://a/storage/images/newsletters/campaign-9/x.jpg"><img src="/hub/storage/images/newsletters/tmp/k/x.jpg.webp">'
            ."<i style=\"background:url('http://b:1/storage/images/newsletters/campaign-9/x.jpg')\"></i>",
            $out
        );

        // End of string boundary
        $this->assertSame('/storage/images/newsletters/campaign-9/x.jpg', MediaPath::rewritePaths('/storage/images/newsletters/tmp/k/x.jpg', $map));

        // Escaped JSON after the caller's normalisation
        $json = json_encode(['src' => 'https://a/storage/images/newsletters/tmp/k/x.jpg']);
        $decoded = json_decode(MediaPath::rewritePaths(str_replace('\/', '/', $json), $map), true);
        $this->assertSame('https://a/storage/images/newsletters/campaign-9/x.jpg', $decoded['src']);

        // URL-encoded form
        $map2 = ['images/newsletters/tmp/k/my pic.jpg' => 'images/newsletters/campaign-9/my pic.jpg'];
        $this->assertSame(
            '<img src="https://a/storage/images/newsletters/campaign-9/my%20pic.jpg">',
            MediaPath::rewritePaths('<img src="https://a/storage/images/newsletters/tmp/k/my%20pic.jpg">', $map2)
        );

        // Replacement strings with $ are literal
        $this->assertSame(
            '/storage/images/newsletters/campaign-9/$1.jpg"',
            MediaPath::rewritePaths('/storage/images/newsletters/tmp/k/x.jpg"', ['images/newsletters/tmp/k/x.jpg' => 'images/newsletters/campaign-9/$1.jpg'])
        );
    }
}
