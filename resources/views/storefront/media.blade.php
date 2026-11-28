<?php $page = 'online-store'; ?>
@extends('layout.mainlayout')

@section('content')
<div class="page-wrapper"><div class="content container-fluid">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2 mb-3">
        <h1 class="h4 mb-0">Storefront product media</h1>
        <a href="{{ route('online-store.settings') }}">Back to Online Store</a>
    </div>
    @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
    @if($errors->any())
        <div class="alert alert-danger"><ul class="mb-0">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    <div class="row g-4">
        <section class="col-lg-5" aria-label="Choose a product">
            <form class="input-group mb-3" method="GET" action="{{ route('online-store.media') }}">
                <input class="form-control" aria-label="Search product name or SKU" name="q" value="{{ $search }}" placeholder="Product name or SKU">
                <button class="btn btn-primary">Search</button>
            </form>
            <div class="list-group mb-3">
                @forelse($products as $product)
                    <a class="list-group-item list-group-item-action{{ $selected?->id === $product->id ? ' active' : '' }}"
                        @if($selected?->id === $product->id) aria-current="true" @endif
                        href="{{ route('online-store.media', array_merge(request()->only(['q', 'page']), ['product' => $product->id])) }}">
                        {{ $product->name }} @if($product->variantLabel()) · {{ $product->variantLabel() }} @endif
                        <small class="d-block">{{ $product->sku }}</small>
                    </a>
                @empty
                    <p class="text-muted">No products found.</p>
                @endforelse
            </div>
            {{ $products->links() }}
        </section>
        @if($selected)
            <section class="col-lg-7">
                <form class="card p-4" method="POST" action="{{ route('online-store.media.update', $selected->id) }}" enctype="multipart/form-data">
                    @csrf @method('PUT')
                    <h2 class="h5">{{ $selected->name }} @if($selected->variantLabel()) · {{ $selected->variantLabel() }} @endif</h2>
                    @if($selected->image_url)
                        <div class="mb-3"><img src="{{ $selected->image_url }}" alt="Main product photo" width="100" height="100" class="rounded object-fit-contain border"></div>
                    @endif
                    @if($selected->storefront_photos)
                        <div class="d-flex flex-wrap gap-3 mb-3">
                            @foreach($selected->storefront_photos as $file)
                                <label class="text-center">
                                    <img src="{{ route('online-store.media.preview', [$selected->id, $file]) }}" alt="Gallery photo {{ $loop->iteration }}" width="100" height="100" class="d-block rounded object-fit-contain border mb-1">
                                    <input class="form-check-input" type="checkbox" name="remove_photos[]" value="{{ $file }}" @checked(in_array($file, (array) old('remove_photos', []), true))> Remove
                                </label>
                            @endforeach
                        </div>
                    @endif
                    <div class="mb-4">
                        <label for="gallery-photos" class="form-label">Additional gallery photos</label>
                        <input class="form-control" type="file" id="gallery-photos" name="photos[]" multiple accept="image/jpeg,image/png,image/webp" aria-describedby="gallery-photo-help">
                        <small class="text-muted" id="gallery-photo-help">Up to four additional JPG, PNG or WebP photos, 4 MB each.</small>
                    </div>
                    @if($selected->storefront_video)
                        <div class="mb-3">
                            <video controls playsinline preload="metadata" class="d-block mb-2 rounded w-100" style="max-height:250px" src="{{ route('online-store.media.preview', [$selected->id, $selected->storefront_video]) }}"></video>
                            <label><input class="form-check-input" type="checkbox" name="remove_video" value="1" @checked(old('remove_video'))> Remove current video</label>
                        </div>
                    @endif
                    <div class="mb-4">
                        <label for="gallery-video" class="form-label">{{ $selected->storefront_video ? 'Replace video' : 'Product video' }}</label>
                        <input class="form-control" type="file" id="gallery-video" name="video" accept="video/mp4,video/webm" aria-describedby="gallery-video-help">
                        <small class="text-muted" id="gallery-video-help">One MP4 (H.264) or WebM clip. Maximum 30 seconds and 20 MB.</small>
                    </div>
                    <button class="btn btn-primary align-self-start">Save gallery</button>
                </form>
            </section>
        @endif
    </div>
</div></div>
@endsection
