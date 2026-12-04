<?php

namespace Tests\Feature;

use App\Jobs\ShareToFacebook;
use App\Models\News;
use App\Support\NewsBanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class NewsBannerTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
    }

    public function test_banners_are_drawn_in_english_and_dari_at_share_size(): void
    {
        $news = $this->automatedNews();

        (new NewsBanner($news))->save();

        $this->assertNotNull($news->banner_image);
        $this->assertNotNull($news->banner_image_fa);
        foreach ([$news->banner_image, $news->banner_image_fa] as $path) {
            Storage::disk('public')->assertExists($path);
            [$width, $height] = getimagesizefromstring(Storage::disk('public')->get($path));
            $this->assertSame([NewsBanner::WIDTH, NewsBanner::HEIGHT], [$width, $height]);
        }

        // The original photo stays, so the banner can be redrawn when the headline is edited.
        Storage::disk('public')->assertExists($news->image);
    }

    public function test_redrawing_replaces_the_old_banner_files(): void
    {
        $news = $this->automatedNews();
        (new NewsBanner($news))->save();
        $old = [$news->banner_image, $news->banner_image_fa];

        $news->update(['title' => 'Edited headline about Afghan women']);
        (new NewsBanner($news))->save();

        foreach ($old as $path) {
            Storage::disk('public')->assertMissing($path);
        }
        Storage::disk('public')->assertExists($news->banner_image);
    }

    public function test_long_dari_headline_is_cut_to_two_lines_without_breaking_letters(): void
    {
        $lines = (new \ReflectionMethod(NewsBanner::class, 'lines'))->invoke(
            new NewsBanner(new News),
            'گزارش تازه UN Women در سال ۲۰۲۶ نشان می‌دهد که ۷۶ درصد زنان دارای معلولیت در افغانستان از کار، آموزش و خدمات صحی (به‌ویژه در ولایات دوردست) بازمانده‌اند و شمار آنان رو به افزایش است',
            'dari', 38, 1004, true,
        );

        $this->assertCount(2, $lines);
        // Visual order puts the end of the sentence, and so the "…", on the left.
        $this->assertStringStartsWith('…', $lines[1]);
        $this->assertTrue(mb_check_encoding($lines[1], 'UTF-8'));
        $this->assertStringNotContainsString('(', $lines[1]);
    }

    public function test_story_without_a_photo_gets_no_banner(): void
    {
        $news = $this->automatedNews(image: null);

        (new NewsBanner($news))->save();

        $this->assertNull($news->banner_image);
        $this->assertNull($news->banner_image_fa);
    }

    public function test_pages_show_the_banner_in_the_visitors_language(): void
    {
        $news = $this->automatedNews();
        (new NewsBanner($news))->save();

        $this->get(route('media.show', $news))
            ->assertOk()
            ->assertSee('storage/'.$news->banner_image, false)
            ->assertSee('<meta property="og:image" content="'.asset('storage/'.$news->banner_image).'">', false)
            ->assertSee('news-banner-image', false);

        $this->get(route('fa.media.show', $news))
            ->assertOk()
            ->assertSee('storage/'.$news->banner_image_fa, false);

        $this->get(route('media'))->assertOk()->assertSee('storage/'.$news->banner_image, false);
    }

    public function test_facebook_gets_the_dari_banner(): void
    {
        config([
            'services.meta.graph_version' => 'v27.0',
            'services.meta.page_id' => '111',
            'services.meta.page_access_token' => 'page-token',
        ]);
        Http::fake(['graph.facebook.com/*' => Http::response(['id' => '333', 'post_id' => '111_444'])]);

        $news = $this->automatedNews();
        (new NewsBanner($news))->save();

        ShareToFacebook::dispatchSync($news);

        Http::assertSent(function (Request $request) use ($news) {
            $photo = collect($request->data())->firstWhere('name', 'source');

            return $request->url() === 'https://graph.facebook.com/v27.0/111/photos'
                && ($photo['filename'] ?? null) === basename($news->banner_image_fa);
        });
    }

    private function automatedNews(?string $image = 'admin/news/auto-photo.jpg'): News
    {
        if ($image !== null) {
            $photo = imagecreatetruecolor(900, 600);
            imagefill($photo, 0, 0, imagecolorallocate($photo, 120, 90, 110));
            ob_start();
            imagejpeg($photo);
            Storage::disk('public')->put($image, ob_get_clean());
        }

        return News::create([
            'title' => 'Afghan women with disabilities are losing access to work and education',
            'title_fa' => 'زنان دارای معلولیت در افغانستان از کار و آموزش بازمانده‌اند',
            'body' => 'English body.',
            'body_fa' => 'متن دری.',
            'image' => $image,
            'is_automated' => true,
            'published_at' => '2026-12-04',
        ]);
    }
}
