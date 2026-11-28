<a class="store-cart-link" href="{{ ($onCartPage ?? false) ? '#store-cart' : $galleryUrl.'#store-cart' }}"
    @unless($onCartPage ?? false) data-store-cart-storage="smartprobook-cart-{{ $store->slug }}" @endunless>
    <i class="fas fa-shopping-cart" aria-hidden="true"></i>
    <span>Cart</span>
    <span id="cart-count" class="store-cart-badge" hidden></span>
</a>
