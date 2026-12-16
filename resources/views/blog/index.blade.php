@extends('layout.landing_nav')

@section('title', 'SmartProbook Business Journal')
@section('body_class', 'blog-public')
@section('meta_description', 'Practical business insights, product guidance, and SmartProbook updates for growing teams.')
@section('style')
    <link rel="stylesheet" href="{{ asset('assets/css/blog.css') }}?v={{ filemtime(public_path('assets/css/blog.css')) }}">
@endsection

@section('content')
@php
    $articlePool = $posts->getCollection()->values();
    $leadPost = $featuredPost;
    if (!$leadPost) {
        $leadPost = $articlePool->shift();
    }
    $latestPosts = $articlePool->take(4);
    $topPosts = $articlePool->slice(4, 4);
    $morePosts = $articlePool->slice(8);
    $hasBlogFilters = request()->filled('search') || request()->filled('category');
@endphp

<main class="blog-site blog-index blog-newspaper">
    <header class="blog-news-masthead">
        <div class="blog-news-masthead-note">
            <span class="blog-news-live-dot" aria-hidden="true"></span>
            <span>Ideas for growing businesses</span>
        </div>
        <a class="blog-news-brand" href="{{ route('blog.index') }}" aria-label="SmartProbook Business Journal home">
            <img src="{{ asset('assets/img/logos.png') }}" alt="SmartProbook logo">
            <span><strong>SmartProbook</strong><small>BUSINESS JOURNAL</small></span>
        </a>
        <form class="blog-news-search" method="GET" action="{{ route('blog.index') }}" role="search">
            <label class="visually-hidden" for="blog-search">Search articles</label>
            <input id="blog-search" type="search" name="search" value="{{ request('search') }}" maxlength="100" placeholder="Search stories">
            @if(request('category'))<input type="hidden" name="category" value="{{ request('category') }}">@endif
            <button type="submit" aria-label="Search articles"><i class="fas fa-search" aria-hidden="true"></i></button>
        </form>
    </header>

    <nav class="blog-news-nav" aria-label="Blog topics">
        <a class="{{ !$hasBlogFilters ? 'is-active' : '' }}" href="{{ route('blog.index') }}">All insights</a>
        @foreach($categories as $category)
            <a class="{{ request('category') === $category ? 'is-active' : '' }}" href="{{ route('blog.index', array_filter(['category' => $category, 'search' => request('search')])) }}">{{ $category }}</a>
        @endforeach
    </nav>

    @if($leadPost)
        <section class="blog-news-layout" aria-label="Latest business stories">
            <aside class="blog-news-rail blog-news-latest" aria-labelledby="latest-news-title">
                <h2 class="blog-news-section-title" id="latest-news-title"><span></span>{{ $hasBlogFilters ? 'Search results' : 'Latest news' }}</h2>
                @forelse($latestPosts as $story)
                    <article class="blog-news-timeline-item">
                        <span class="blog-news-time">{{ $story->published_at?->diffForHumans() }}</span>
                        <h3><a href="{{ route('blog.show', $story->slug) }}">{{ $story->title }}</a></h3>
                        <a class="blog-news-category" href="{{ route('blog.index', ['category' => $story->category]) }}">{{ $story->category }}</a>
                    </article>
                @empty
                    <p class="blog-news-empty">More stories are coming soon.</p>
                @endforelse
            </aside>

            <article class="blog-news-lead">
                <a class="blog-news-lead-image" href="{{ route('blog.show', $leadPost->slug) }}" aria-label="Read {{ $leadPost->title }}">
                    @if($leadPost->cover_path)
                        <img src="{{ route('media.public', ['path' => $leadPost->cover_path]) }}" alt="{{ $leadPost->title }}" fetchpriority="high">
                    @else
                        <span class="blog-news-image-placeholder"><i class="fas fa-book-open" aria-hidden="true"></i></span>
                    @endif
                    <span class="blog-news-lead-label">Top story</span>
                </a>
                <div class="blog-news-lead-copy">
                    <a class="blog-news-category" href="{{ route('blog.index', ['category' => $leadPost->category]) }}">{{ $leadPost->category }}</a>
                    <h1><a href="{{ route('blog.show', $leadPost->slug) }}">{{ $leadPost->title }}</a></h1>
                    <p>{{ $leadPost->summary }}</p>
                    <div class="blog-news-lead-meta">
                        <span>{{ $leadPost->author?->name ?: 'SmartProbook Editorial' }}</span>
                        <span>{{ $leadPost->published_at?->format('d M Y') }}</span>
                        <span>{{ $leadPost->reading_time_minutes }} min read</span>
                    </div>
                    <a class="blog-news-read-button" href="{{ route('blog.show', $leadPost->slug) }}">Read the full story <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                </div>
            </article>

            <aside class="blog-news-rail blog-news-top" aria-labelledby="top-news-title">
                <h2 class="blog-news-section-title" id="top-news-title"><span aria-hidden="true"></span>Top stories</h2>
                @forelse($topPosts as $story)
                    <article class="blog-news-top-item">
                        <div>
                            <h3><a href="{{ route('blog.show', $story->slug) }}">{{ $story->title }}</a></h3>
                            <a class="blog-news-category" href="{{ route('blog.index', ['category' => $story->category]) }}">{{ $story->category }}</a>
                        </div>
                        <a class="blog-news-thumb" href="{{ route('blog.show', $story->slug) }}" tabindex="-1" aria-hidden="true">
                            @if($story->cover_path)
                                <img src="{{ route('media.public', ['path' => $story->cover_path]) }}" alt="" loading="lazy">
                            @else
                                <i class="fas fa-book-open" aria-hidden="true"></i>
                            @endif
                        </a>
                    </article>
                @empty
                    <p class="blog-news-empty">More top stories will appear here.</p>
                @endforelse
            </aside>
        </section>

        @if($morePosts->isNotEmpty())
            <section class="blog-news-more" aria-labelledby="more-stories-title">
                <div class="blog-news-more-heading">
                    <div><span class="blog-section-eyebrow">From the journal</span><h2 id="more-stories-title">More stories</h2></div>
                    <span>{{ $posts->total() }} {{ \Illuminate\Support\Str::plural('article', $posts->total()) }}</span>
                </div>
                <div class="blog-grid">
                    @foreach($morePosts as $post)
                        @include('blog.partials.post-card', ['post' => $post])
                    @endforeach
                </div>
            </section>
        @endif

        @if($posts->hasPages())
            <div class="blog-pagination">{{ $posts->links('pagination::simple-bootstrap-5') }}</div>
        @endif
    @else
        <div class="blog-empty-state">
            <i class="fas fa-search" aria-hidden="true"></i>
            <strong>No articles found</strong>
            <p class="mb-0">Try another search or choose a different topic.</p>
            <a class="blog-news-read-button" href="{{ route('blog.index') }}">Browse all insights</a>
        </div>
    @endif
</main>
@endsection
