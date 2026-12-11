@extends('layouts.app')

@section('content')
@php($title = $newsItem->translated('title'))
@push('head')
{{-- "@@context" is Blade's escape for "@context"; unescaped, Blade compiles it as its own @context directive. --}}
<script type="application/ld+json">{!! json_encode(array_filter([
    '@@context' => 'https://schema.org',
    '@type' => 'NewsArticle',
    'headline' => \Illuminate\Support\Str::limit($title, 110, ''),
    'description' => $newsItem->metaDescription(),
    'image' => $newsItem->displayImage() ? [asset('storage/'.$newsItem->displayImage())] : null,
    'datePublished' => ($newsItem->created_at ?? $newsItem->published_at)->toIso8601String(),
    'dateModified' => ($newsItem->updated_at ?? $newsItem->published_at)->toIso8601String(),
    'inLanguage' => app()->getLocale() === 'fa' ? 'fa-AF' : 'en',
    'mainEntityOfPage' => url()->current(),
    'author' => ['@type' => 'Organization', 'name' => 'Movement of Afghan Women in Exile', 'url' => url('/')],
    'publisher' => ['@type' => 'Organization', 'name' => 'Movement of Afghan Women in Exile', 'url' => url('/'), 'logo' => ['@type' => 'ImageObject', 'url' => asset('logo.png')]],
    'isBasedOn' => array_column($newsItem->credibleSources(), 'url') ?: null,
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush
<x-page-hero :eyebrow="__('News')" :title="$title" :description="$newsItem->published_at->translatedFormat('j F Y')" />

<section class="tight activity-page">
    <div class="wrap">
        <div class="archive-entry archive-entry--detail activity-detail">
            <div class="activity-detail__media">
                @if($newsItem->displayImage())
                    <img @class(['activity-detail__image', 'news-banner-image' => $newsItem->hasBanner()]) src="{{ asset('storage/'.$newsItem->displayImage()) }}" alt="{{ $title }}" fetchpriority="high">
                @else
                    <x-media-placeholder class="activity-detail__placeholder" :label="__('Photo coming soon')" />
                @endif
            </div>
            <div class="archive-text">
                <div class="archive-tag">{{ __('News') }}<span class="sub">{{ $newsItem->published_at->translatedFormat('j F Y') }}</span></div>
                <h3 dir="auto">{{ $title }}</h3>

                @foreach($newsItem->contentBlocks() as $block)
                    @if($block['type'] === 'heading')
                        <h4 class="news-detail__heading" dir="auto">{{ $block['text'] }}</h4>
                    @else
                        <p dir="auto">{{ $block['text'] }}</p>
                    @endif
                @endforeach

                @php($sources = $newsItem->credibleSources())
                @if($sources !== [])
                    <div class="news-detail__sources">
                        <h4 class="news-detail__heading">{{ __('Credible Sources') }}</h4>
                        <ul>
                            @foreach($sources as $source)
                                <li><a href="{{ $source['url'] }}" target="_blank" rel="noopener noreferrer">{{ $source['title'] }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endif

                @php($hashtags = $newsItem->hashtagList())
                @if($hashtags !== [])
                    <div class="news-detail__hashtags" aria-label="{{ __('Suggested Hashtags') }}">
                        @foreach($hashtags as $tag)
                            <span class="news-detail__hashtag">{{ $tag }}</span>
                        @endforeach
                    </div>
                @endif

                <a class="archive-readmore" href="{{ localized_route('media') }}">{{ __('Back to news') }}</a>
            </div>
        </div>
    </div>
</section>
@endsection
