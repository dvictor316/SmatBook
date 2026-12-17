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
    $previousPosts = $articlePool->slice(8, 5);
    if ($previousPosts->count() < 5) {
        $previousPosts = $articlePool->take(5);
    }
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
        <section class="blog-news-video-ads" aria-label="Business video highlights">
            <figure class="blog-news-video-ad">
                <video autoplay muted loop playsinline controls preload="metadata" poster="{{ asset('assets/video/blog-business-story.jpg') }}" aria-label="A small business owner reviewing the day’s accounts">
                    <source src="{{ asset('assets/video/blog-business-story.mp4') }}" type="video/mp4">
                </video>
                <figcaption><span>Business spotlight</span><span>Small business, big ideas</span></figcaption>
            </figure>
            <figure class="blog-news-video-ad">
                <video autoplay muted loop playsinline controls preload="metadata" poster="{{ asset('assets/video/blog-business-growth.jpg') }}" aria-label="Business owners meeting to plan their next steps">
                    <source src="{{ asset('assets/video/blog-business-growth.mp4') }}" type="video/mp4">
                </video>
                <figcaption><span>Ideas in motion</span><span>Plan your next step</span></figcaption>
            </figure>
        </section>
    </header>

    <nav class="blog-news-nav" aria-label="Blog topics">
        <a class="{{ !$hasBlogFilters ? 'is-active' : '' }}" href="{{ route('blog.index') }}">All insights</a>
        @foreach($categories as $category)
            <a class="{{ request('category') === $category ? 'is-active' : '' }}" href="{{ route('blog.index', array_filter(['category' => $category, 'search' => request('search')])) }}">{{ $category }}</a>
        @endforeach
    </nav>

    @if($leadPost)
        <section class="blog-news-layout" aria-label="Latest business stories">
            <article class="blog-news-feature-visual">
                <a class="blog-news-lead-image" href="{{ route('blog.show', $leadPost->slug) }}" aria-label="Read {{ $leadPost->title }}">
                    @if($leadPost->cover_path)
                        <img src="{{ route('media.public', ['path' => $leadPost->cover_path]) }}" alt="{{ $leadPost->title }}" fetchpriority="high">
                    @else
                        <span class="blog-news-image-placeholder"><i class="fas fa-book-open" aria-hidden="true"></i></span>
                    @endif
                    <span class="blog-news-lead-label"><i class="fas fa-star" aria-hidden="true"></i> Editor's pick</span>
                </a>
            </article>

            <div class="blog-news-story-stack">
                <article class="blog-news-lead-copy">
                    <a class="blog-news-category" href="{{ route('blog.index', ['category' => $leadPost->category]) }}">{{ $leadPost->category }}</a>
                    <h1><a href="{{ route('blog.show', $leadPost->slug) }}">{{ $leadPost->title }}</a></h1>
                    <p>{{ $leadPost->summary }}</p>
                    <div class="blog-news-lead-meta">
                        <span>{{ $leadPost->author?->name ?: 'SmartProbook Editorial' }}</span>
                        <span>{{ $leadPost->published_at?->format('d M Y') }}</span>
                        <span>{{ $leadPost->reading_time_minutes }} min read</span>
                    </div>
                    <a class="blog-news-read-button" href="{{ route('blog.show', $leadPost->slug) }}">Read the full story <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                </article>

                <div class="blog-news-stack-lists">
                    <aside class="blog-news-rail blog-news-latest" aria-labelledby="latest-news-title">
                        <h2 class="blog-news-section-title" id="latest-news-title"><span></span>{{ $hasBlogFilters ? 'More results' : 'Latest news' }}</h2>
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
                </div>
            </div>

            @if($previousPosts->isNotEmpty())
                <section class="blog-news-under-image" aria-labelledby="more-stories-title">
                    <div class="blog-news-more-heading">
                        <div>
                            <span class="blog-section-eyebrow">Explore the archive</span>
                            <h2 id="more-stories-title">Previous posts</h2>
                        </div>
                        <span>{{ $posts->total() }} {{ \Illuminate\Support\Str::plural('article', $posts->total()) }}</span>
                    </div>

                    <div class="blog-news-previous-list">
                        @foreach($previousPosts as $post)
                            @if($loop->iteration === 3 && $previousPosts->count() > 2)
                                <aside class="blog-news-inline-ad" aria-label="Advertisement space">
                                    <span class="blog-news-ad-label">Advertisement</span>
                                    <div class="blog-news-inline-ad-icon" aria-hidden="true"><i class="fas fa-bullhorn"></i></div>
                                    <div class="blog-news-inline-ad-copy">
                                        <span class="blog-section-eyebrow">Reach business owners</span>
                                        <h3>Put your brand alongside useful business stories.</h3>
                                        <p>Ask us about advertising in the SmartProbook Business Journal.</p>
                                    </div>
                                    <a class="blog-news-read-button" href="{{ route('landing.contact') }}">Enquire about advertising <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
                                </aside>
                            @endif

                            <article class="blog-news-previous-card">
                                <a class="blog-news-previous-image" href="{{ route('blog.show', $post->slug) }}" aria-label="Read {{ $post->title }}">
                                    @if($post->cover_path)
                                        <img src="{{ route('media.public', ['path' => $post->cover_path]) }}" alt="{{ $post->title }}" loading="lazy">
                                    @else
                                        <i class="fas fa-book-open" aria-hidden="true"></i>
                                    @endif
                                </a>
                                <div class="blog-news-previous-copy">
                                    <a class="blog-news-category" href="{{ route('blog.index', ['category' => $post->category]) }}">{{ $post->category }}</a>
                                    <h3><a href="{{ route('blog.show', $post->slug) }}">{{ $post->title }}</a></h3>
                                    <p>{{ $post->summary }}</p>
                                    <span class="blog-news-previous-date">{{ $post->published_at?->format('d M Y') }}</span>
                                </div>
                            </article>
                        @endforeach
                    </div>
                </section>
            @endif
        </section>

    @else
        <div class="blog-empty-state">
            <i class="fas fa-search" aria-hidden="true"></i>
            <strong>No articles found</strong>
            <p class="mb-0">Try another search or choose a different topic.</p>
            <a class="blog-news-read-button" href="{{ route('blog.index') }}">Browse all insights</a>
        </div>
    @endif

    @if($posts->hasPages())
        <div class="blog-pagination">{{ $posts->links('pagination::simple-bootstrap-5') }}</div>
    @endif

    <section class="blog-news-support-grid" aria-label="Explore and advertise">
        <article class="blog-news-map-card">
            <div class="blog-news-support-heading">
                <span class="blog-section-eyebrow">Explore</span>
                <h2>Business across Nigeria</h2>
                <p>Explore cities and regions across Nigeria.</p>
            </div>
            <iframe
                title="Map of Nigeria"
                src="https://www.openstreetmap.org/export/embed.html?bbox=2.6%2C4.2%2C14.8%2C13.9&amp;layer=mapnik"
                loading="lazy"
                referrerpolicy="strict-origin-when-cross-origin"></iframe>
            <a class="blog-news-map-link" href="https://www.openstreetmap.org/#map=6/9.0820/8.6753" target="_blank" rel="noopener noreferrer">Open larger map <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i></a>
        </article>

        <aside class="blog-news-ad-card" aria-label="Advertisement space">
            <span class="blog-news-ad-label">Advertisement</span>
            <div class="blog-news-ad-mark" aria-hidden="true"><i class="fas fa-bullhorn"></i></div>
            <span class="blog-section-eyebrow">Reach business owners</span>
            <h2>Put your brand in the conversation.</h2>
            <p>Promote a useful product or service to readers building and managing businesses.</p>
            <a class="blog-news-read-button" href="{{ route('landing.contact') }}">Ask about advertising <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
        </aside>
    </section>

</main>
@endsection
