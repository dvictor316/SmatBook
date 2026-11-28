@php
    $preview = $preview ?? false;
    $galleryProducts = collect([$product])->concat($preview ? [] : ($product->storefront_variants ?? []))->unique('id');
    $photos = $galleryProducts->flatMap(fn ($item) => collect([$item->image_url])
        ->concat(collect($item->storefront_photos ?? [])->map(fn ($file) => $item->storefrontMediaUrl($store, $file)))
        ->filter()->map(fn ($url) => ['url' => $url, 'type' => 'image']));
    $videos = $galleryProducts->filter(fn ($item) => filled($item->storefront_video))
        ->map(fn ($item) => ['url' => $item->storefrontMediaUrl($store, $item->storefront_video), 'type' => 'video']);
    $media = $photos->concat($videos)->unique('url')->values();
@endphp
<section class="store-product-media{{ $preview ? ' store-product-media--preview' : '' }}" data-store-media
    @if($preview) data-media-preview @endif aria-label="{{ $product->name }} media">
    <div class="store-media-stage" @if($media->count() > 1) tabindex="0" @endif data-media-stage aria-label="Product media">
        @forelse($media as $item)
            <div class="store-media-frame" data-media-frame="{{ $item['type'] }}" @if(!$loop->first) hidden @endif>
                @if($item['type'] === 'video')
                    <video controls playsinline preload="none" src="{{ $item['url'] }}" aria-label="Video of {{ $product->name }}"></video>
                @else
                    <img src="{{ $item['url'] }}" alt="{{ $product->name }}{{ $photos->count() > 1 ? ' · photo '.$loop->iteration : '' }}"
                        loading="{{ $loop->first && !$preview ? 'eager' : 'lazy' }}" decoding="async" draggable="false">
                @endif
            </div>
        @empty
            <div class="store-media-empty"><i class="fas fa-box-open" aria-hidden="true"></i><span>Product photo unavailable</span></div>
        @endforelse
        @if($media->count() > 1)
            <div class="store-media-arrows" data-media-controls hidden>
                <button type="button" data-media-prev aria-label="Previous media"><i class="fas fa-chevron-left" aria-hidden="true"></i></button>
                <button type="button" data-media-next aria-label="Next media"><i class="fas fa-chevron-right" aria-hidden="true"></i></button>
            </div>
        @endif
    </div>
    @if($media->count() > 1)
        <div class="store-media-thumbnails" data-media-controls hidden role="group" aria-label="Choose product media">
            @foreach($media as $item)
                <button type="button" data-media-index="{{ $loop->index }}" data-media-url="{{ $item['url'] }}"
                    aria-pressed="{{ $loop->first ? 'true' : 'false' }}" aria-label="{{ $item['type'] === 'video' ? 'Show product video' : 'Show photo '.$loop->iteration }}">
                    @if($item['type'] === 'video')
                        <i class="fas fa-play" aria-hidden="true"></i><span>Video</span>
                    @else
                        <img src="{{ $item['url'] }}" alt="" loading="lazy" decoding="async" draggable="false">
                    @endif
                </button>
            @endforeach
        </div>
    @endif
    @if($preview && $media->count() > 0 && $media->first()['type'] === 'image')
        <button type="button" class="store-media-toggle" data-media-toggle hidden>Pause preview</button>
    @endif
</section>
