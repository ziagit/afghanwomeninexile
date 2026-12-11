<?php

namespace App\Jobs;

use App\Models\Activity;
use App\Models\News;
use App\Services\FacebookPage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Str;
use Throwable;

// Posts a new News item or Activity to the Facebook Page in the background,
// so saving in the admin never waits on Facebook.
class ShareToFacebook implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var array<int, int> */
    public array $backoff = [60, 300];

    public function __construct(public News|Activity $item)
    {
    }

    public function handle(FacebookPage $facebook): void
    {
        if ($this->item->facebook_post_id) {
            return;
        }

        $image = $this->item instanceof News ? $this->item->shareImage() : $this->item->image;
        $postId = $facebook->publish($this->message(), $this->link(), $image);

        $this->item->forceFill(['facebook_post_id' => $postId, 'facebook_error' => null])->save();
    }

    public function failed(Throwable $exception): void
    {
        $this->item->forceFill(['facebook_error' => Str::limit($exception->getMessage(), 500)])->save();
    }

    // Shares the Dari version when available (falling back to English only if Dari is empty).
    // Activities in both languages go out in full: Dari first, then the English translation under it.
    private function message(): string
    {
        $item = $this->item;
        $hasDari = filled($item->title_fa) || filled($item->body_fa);

        if ($item instanceof Activity && $hasDari && filled($item->body)) {
            return collect([
                $item->title_fa,
                implode("\n\n", $this->paragraphs((string) $item->body_fa)),
                '———',
                $item->title,
                implode("\n\n", $this->paragraphs((string) $item->body)),
                '📄 متن کامل: ' . route('fa.activities.show', $item->id),
                '📄 Full text in English: ' . route('activities.show', $item->id),
            ])->filter()->implode("\n\n");
        }

        $title = $hasDari
            ? (filled($item->title_fa) ? $item->title_fa : null)
            : $item->title;

        $bodySource = $hasDari
            ? (string) ($item->body_fa ?? '')
            : (string) ($item->body ?? '');

        $paragraphs = $item instanceof News
            ? array_values(array_map(
                static fn (array $block): string => $block['text'],
                array_filter(
                    $item->contentBlocks($bodySource),
                    static fn (array $block): bool => $block['type'] === 'paragraph',
                ),
            ))
            : $this->paragraphs($bodySource);

        // Activities (statements, events) go out in full; news stays a short teaser that links to the site.
        $excerpt = $item instanceof News
            ? Str::limit(implode("\n\n", array_slice($paragraphs, 0, 2)), 600)
            : implode("\n\n", $paragraphs);
        $hashtags = $item instanceof News ? implode(' ', $item->hashtagList()) : '';

        return collect([$title, $excerpt, $hashtags])->filter()->implode("\n\n");
    }

    /** @return array<int, string> */
    private function paragraphs(string $body): array
    {
        return array_values(array_filter(array_map('trim', preg_split("/\R{2,}/", trim($body)) ?: [])));
    }

    private function link(): string
    {
        $hasDari = filled($this->item->title_fa) || filled($this->item->body_fa);

        if ($this->item instanceof Activity) {
            return $hasDari
                ? route('fa.activities.show', $this->item->id)
                : route('activities.show', $this->item->id);
        }

        return $hasDari
            ? route('fa.media.show', $this->item)
            : route('media.show', $this->item);
    }
}
