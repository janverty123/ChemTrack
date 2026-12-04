<?php

namespace Tests\Unit;

use App\Services\GoogleFormLink;
use App\Services\VideoEmbed;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class VideoEmbedTest extends TestCase
{
    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function playableLinks(): array
    {
        return [
            'YouTube watch link' => ['https://www.youtube.com/watch?v=dQw4w9WgXcQ&list=x', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0&playsinline=1'],
            'YouTube short link with start' => ['https://youtu.be/dQw4w9WgXcQ?t=42', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0&playsinline=1&start=42'],
            'YouTube Shorts' => ['https://m.youtube.com/shorts/dQw4w9WgXcQ', 'https://www.youtube-nocookie.com/embed/dQw4w9WgXcQ?enablejsapi=1&rel=0&playsinline=1'],
            'Vimeo' => ['https://vimeo.com/76979871', 'https://player.vimeo.com/video/76979871?dnt=1'],
            'unlisted Vimeo' => ['https://vimeo.com/76979871/abc123ef', 'https://player.vimeo.com/video/76979871?h=abc123ef&dnt=1'],
            'Google Drive' => ['https://drive.google.com/file/d/1AbCdEfGhIjKlMnOp/view?usp=sharing', 'https://drive.google.com/file/d/1AbCdEfGhIjKlMnOp/preview'],
        ];
    }

    #[DataProvider('playableLinks')]
    public function test_recognised_links_play_inside_chemtrack(string $link, string $player): void
    {
        $this->assertSame($player, VideoEmbed::resolve($link)['src']);
    }

    public function test_only_youtube_and_vimeo_can_report_the_end_of_a_video(): void
    {
        $this->assertTrue(VideoEmbed::resolve('https://youtu.be/dQw4w9WgXcQ')['tracksEnd']);
        $this->assertFalse(VideoEmbed::resolve('https://drive.google.com/file/d/1AbCdEfGhIjKlMnOp/view')['tracksEnd']);
    }

    public function test_other_links_are_not_embedded(): void
    {
        $this->assertNull(VideoEmbed::resolve('https://example.com/watch?v=dQw4w9WgXcQ'));
        $this->assertNull(VideoEmbed::resolve('http://www.youtube.com/watch?v=dQw4w9WgXcQ'));
        $this->assertNull(VideoEmbed::resolve('https://www.youtube.com/watch?v=bad"id'));
        $this->assertNull(VideoEmbed::resolve(null));
    }

    public function test_google_form_links_become_the_embedded_responder_view(): void
    {
        $this->assertSame('https://docs.google.com/forms/d/e/1FAIpQLSd/viewform?embedded=true&entry.123=ST1-G', GoogleFormLink::embedUrl('https://docs.google.com/forms/d/e/1FAIpQLSd/viewform?usp=pp_url&entry.123=ST1-G'));
        $this->assertSame('https://docs.google.com/forms/d/1AbC/viewform?embedded=true', GoogleFormLink::embedUrl('https://docs.google.com/forms/d/1AbC/edit'));
        $this->assertNull(GoogleFormLink::embedUrl('https://forms.gle/Synthetic123'));
    }
}
