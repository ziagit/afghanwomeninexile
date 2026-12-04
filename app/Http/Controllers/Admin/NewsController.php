<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\ShareToFacebook;
use App\Models\News;
use App\Services\AutomatedNewsPublisher;
use App\Services\FacebookPage;
use App\Services\GeminiNewsEditor;
use App\Support\NewsBanner;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Throwable;

class NewsController extends Controller
{
    public function index(Request $request): View
    {
        $search = $request->string('search')->trim()->toString();
        $news = News::query()
            ->when($search !== '', function ($query) use ($search) {
                $query->where(function ($query) use ($search) {
                    $query->where('title', 'like', '%' . $search . '%')
                        ->orWhere('body', 'like', '%' . $search . '%')
                        ->orWhere('title_fa', 'like', '%' . $search . '%')
                        ->orWhere('body_fa', 'like', '%' . $search . '%');
                });
            })
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->paginate(10)
            ->withQueryString();

        return view('admin.news.index', [
            'pageTitle' => 'Manage News',
            'news' => $news,
            'search' => $search,
        ]);
    }

    public function create(): View
    {
        return view('admin.news.create', [
            'pageTitle' => 'Create News',
            'newsItem' => new News(['published_at' => now()]),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $this->validateRequest($request);
        $data['image'] = $this->storeImage($request);

        $news = News::create($data);

        return redirect()->route('admin.news.index')->with('status', 'News created successfully.' . $this->shareToFacebook($request, $news));
    }

    public function edit(News $news): View
    {
        return view('admin.news.edit', [
            'pageTitle' => 'Edit News',
            'newsItem' => $news,
        ]);
    }

    public function update(Request $request, News $news): RedirectResponse
    {
        $data = $this->validateRequest($request);

        if ($request->hasFile('image')) {
            $this->deleteImage($news->image);
            $data['image'] = $this->storeImage($request);
        } else {
            unset($data['image']);
        }

        $news->update($data);

        // Automated stories carry the headline on their photo, so redraw it when either changes.
        if ($news->is_automated && $news->wasChanged(['title', 'title_fa', 'image'])) {
            (new NewsBanner($news))->save();
        }

        return redirect()->route('admin.news.index')->with('status', 'News updated successfully.' . $this->shareToFacebook($request, $news));
    }

    public function destroy(News $news): RedirectResponse
    {
        $this->deleteImage($news->image);
        $this->deleteImage($news->banner_image);
        $this->deleteImage($news->banner_image_fa);
        $news->delete();

        return redirect()->route('admin.news.index')->with('status', 'News deleted successfully.');
    }

    public function generate(AutomatedNewsPublisher $publisher): RedirectResponse
    {
        if (! GeminiNewsEditor::isConfigured()) {
            return redirect()->route('admin.news.index')
                ->with('upload_error', 'AI news editor is not configured. Set GOOGLE_GEMINI_API_KEY or AI_GATEWAY_KEY in .env first.');
        }

        try {
            $result = $publisher->publish(shareToFacebook: true, syncFacebook: false, force: true);
        } catch (Throwable $exception) {
            return redirect()->route('admin.news.index')
                ->with('upload_error', 'Could not generate automated news: ' . $exception->getMessage());
        }

        if ($result['status'] === 'rejected') {
            return redirect()->route('admin.news.index')
                ->with('upload_error', 'The drafted story "' . $result['title'] . '" failed the accuracy checks, so nothing was published: ' . implode(' ', $result['issues']));
        }

        if ($result['status'] !== 'published' || ! $result['news'] instanceof News) {
            return redirect()->route('admin.news.index')
                ->with('status', 'No verified news story from the past 24 hours was found from credible sources.');
        }

        $note = match ($result['facebook']) {
            'queued' => ' It will be shared to Facebook shortly.',
            'not_configured' => ' Facebook is not configured, so it was not shared.',
            default => '',
        };

        return redirect()->route('admin.news.index')
            ->with('status', 'Automated news published: "' . $result['news']->title . '".' . $note);
    }

    private function validateRequest(Request $request): array
    {
        return $request->validate([
            'title' => ['required', 'string', 'max:255'],
            'title_fa' => ['nullable', 'string', 'max:255'],
            'body' => ['required', 'string'],
            'body_fa' => ['nullable', 'string'],
            'hashtags' => ['nullable', 'string', 'max:500'],
            'published_at' => ['required', 'date'],
            'image' => ['nullable', 'image', 'max:1024'],
        ], [
            'image.max' => 'This file size is too large. Please optimize and upload.',
        ]);
    }

    // Queues the Facebook post when "Share to Facebook" was ticked; returns a note for the status message.
    private function shareToFacebook(Request $request, News $news): string
    {
        if (! $request->boolean('share_facebook') || $news->facebook_post_id) {
            return '';
        }

        if (! FacebookPage::isConfigured()) {
            return ' Facebook is not configured, so it was not shared.';
        }

        ShareToFacebook::dispatch($news);

        return ' It will be shared to Facebook shortly.';
    }

    private function storeImage(Request $request): ?string
    {
        if (! $request->hasFile('image')) {
            return null;
        }

        return $request->file('image')->store('admin/news', 'public');
    }

    private function deleteImage(?string $path): void
    {
        if ($path) {
            Storage::disk('public')->delete($path);
        }
    }
}
