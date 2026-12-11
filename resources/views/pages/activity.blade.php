@extends('layouts.app')

@section('content')
@push('head')
{{-- "@@context" is Blade's escape for "@context"; unescaped, Blade compiles it as its own @context directive. --}}
<script type="application/ld+json">{!! json_encode(array_filter([
    '@@context' => 'https://schema.org',
    '@type' => 'Article',
    'headline' => \Illuminate\Support\Str::limit($activity['title'], 110, ''),
    'description' => $metaDescription,
    'image' => $activity['image'] ? [$activity['image']] : null,
    'datePublished' => $activity['publishedAt']?->toIso8601String(),
    'dateModified' => ($activity['updatedAt'] ?? $activity['publishedAt'])?->toIso8601String(),
    'inLanguage' => app()->getLocale() === 'fa' ? 'fa-AF' : 'en',
    'mainEntityOfPage' => url()->current(),
    'author' => ['@type' => 'Organization', 'name' => 'Movement of Afghan Women in Exile', 'url' => url('/')],
    'publisher' => ['@type' => 'Organization', 'name' => 'Movement of Afghan Women in Exile', 'url' => url('/'), 'logo' => ['@type' => 'ImageObject', 'url' => asset('logo.png')]],
]), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush
<x-page-hero eyebrow="{{ $activity['tag'] }}" title="{{ $activity['title'] }}" description="{{ $activity['sub'] }}" />

<section class="tight activity-page">
    <div class="wrap">
        <div class="archive-entry archive-entry--detail activity-detail">
            <div class="activity-detail__media">
                @if(!empty($activity['image']))
                    <img class="activity-detail__image" src="{{ $activity['image'] }}" alt="{{ $activity['imageAlt'] ?? $activity['title'] }}" fetchpriority="high">
                @else
                    <x-media-placeholder class="activity-detail__placeholder" :label="__('Photo coming soon')" />
                @endif
            </div>
            <div class="archive-text">
                <div class="archive-tag">{{ $activity['tag'] }}<span class="sub" dir="auto">{{ $activity['sub'] }}</span></div>
                <h3 dir="auto">{{ $activity['title'] }}</h3>

                @foreach($activity['paragraphs'] as $paragraph)
                    <p dir="auto">{{ $paragraph }}</p>
                @endforeach

                <a class="archive-readmore" href="{{ localized_route('activities') }}">{{ __('Back to archive') }}</a>
            </div>
        </div>
    </div>
</section>
@endsection
