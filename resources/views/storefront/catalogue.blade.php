<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    @include('storefront.partials.mobile-menu-bootstrap')
    <meta name="theme-color" content="#ffffff">
    <title>{{ $store->store_name }} | Online Store</title>
    <meta name="description" content="{{ str($store->description ?: 'Browse products and place an order online.')->limit(155) }}">
    <link rel="manifest" href="{{ asset('manifest.webmanifest') }}">
    <link rel="icon" href="{{ asset('assets/img/log-favicon.png') }}">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/bootstrap/5.3.0/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.4.0/css/all.min.css">
    <style>
        :root{--navy:#062354;--blue:#1463d6;--red:#d7193f;--gold:#d7a928;--ink:#0b1830;--line:#dbe4f0;--soft:#f4f7fb}*{box-sizing:border-box}body{margin:0;background:var(--soft);color:var(--ink);font-family:Arial,sans-serif;letter-spacing:0}.store-nav{background:#fff;border-bottom:1px solid var(--line);position:sticky;top:0;z-index:20}.store-nav-inner{max-width:1320px;margin:auto;padding:14px 20px;display:flex;align-items:center;justify-content:space-between;gap:18px}.brand{display:flex;align-items:center;gap:12px;color:var(--navy);text-decoration:none;font-weight:800;font-size:1.1rem}.brand img{width:46px;height:46px;object-fit:contain}.store-search{width:min(480px,55vw);display:flex}.store-search input{border-radius:5px 0 0 5px}.store-search button{border-radius:0 5px 5px 0}.store-head{background:var(--navy);color:#fff;padding:44px 20px}.store-head-inner{max-width:1320px;margin:auto}.store-head h1{font-size:clamp(1.8rem,4vw,3rem);font-weight:800;margin:0 0 10px}.store-head p{max-width:760px;color:#d9e5f8;margin:0}.store-main{max-width:1320px;margin:auto;padding:30px 20px 60px}.product-grid{display:grid;grid-template-columns:repeat(4,minmax(0,1fr));gap:18px}.product{background:#fff;border:1px solid var(--line);border-radius:6px;overflow:hidden;display:flex;flex-direction:column;min-width:0}.product-media{aspect-ratio:4/3;background:#edf3fb;display:flex;align-items:center;justify-content:center;overflow:hidden}.product-media img{width:100%;height:100%;object-fit:cover}.product-media i{font-size:3rem;color:var(--blue)}.product-body{padding:16px;display:flex;flex-direction:column;gap:9px;flex:1}.product h2{font-size:1rem;font-weight:800;margin:0;overflow-wrap:anywhere}.price{font-size:1.25rem;font-weight:800;color:var(--navy)}.stock{font-size:.82rem;color:#53708f}.quantity{display:flex;align-items:center;gap:8px;margin-top:auto}.quantity input{width:82px}.checkout{margin-top:28px;background:#fff;border:1px solid var(--line);border-top:4px solid var(--red);padding:24px;border-radius:6px}.checkout h2{font-size:1.35rem;font-weight:800}.btn-order{background:var(--red);color:#fff;border:0;border-radius:5px;font-weight:800;padding:13px 22px}.btn-order:hover{background:#b91335;color:#fff}.store-footer{background:var(--navy);color:#d9e5f8;padding:28px 20px}.store-footer-inner{max-width:1320px;margin:auto;display:flex;justify-content:space-between;gap:20px;flex-wrap:wrap}@media(max-width:992px){.product-grid{grid-template-columns:repeat(2,minmax(0,1fr))}}@media(max-width:576px){.store-nav-inner{align-items:flex-start;flex-direction:column}.store-search{width:100%}.product-grid{grid-template-columns:1fr}.store-head{padding:32px 16px}.store-main{padding:22px 14px 44px}}
    </style>
    <style>
        :root{--navy:#062354;--blue:#1463d6;--red:#d7193f;--gold:#d7a928;--ink:#0b1830;--line:#dbe4f0;--soft:#f4f7fb}
        body{font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;background:var(--soft);color:var(--ink)}
        .store-nav{background:rgba(255,255,255,.96);border-color:var(--line);backdrop-filter:blur(12px)}
        .store-nav-inner,.store-head-inner,.store-main,.store-footer-inner{max-width:1440px}
        .store-nav-inner{padding-top:16px;padding-bottom:16px}
        .brand{color:var(--navy);letter-spacing:.02em}
        .brand img{width:42px;height:42px}
        .store-search input{border-color:#dbe4f0;padding:.72rem .9rem}
        .store-search button{background:var(--navy);border-color:var(--navy);color:#fff;padding-inline:1.1rem}
        .gallery-nav-links{display:flex;align-items:center;gap:18px;white-space:nowrap}
        .gallery-nav-links a{color:#52627a;font-size:.86rem;font-weight:750;text-decoration:none}
        .gallery-nav-links a:hover,.gallery-nav-links a[aria-current=page]{color:var(--navy)}
        .gallery-nav-links a[aria-current=page]{padding:10px 13px;background:var(--gold);color:var(--navy)}
        .gallery-nav-about{padding:9px 12px;border:1px solid rgba(215,169,40,.6);border-radius:3px}
        .store-head{position:relative;isolation:isolate;overflow:hidden;padding:clamp(58px,9vw,116px) 24px;background:#062354;border-bottom:1px solid rgba(215,169,40,.4)}
        .store-head-product-image{position:absolute;z-index:-2;inset:0;width:100%;height:100%;object-fit:cover;object-position:center 42%;opacity:.48;filter:saturate(.78) contrast(.94) brightness(1.08)}
        .store-head:before{content:"";position:absolute;z-index:-1;inset:0;background:linear-gradient(90deg,rgba(4,24,50,.82) 0%,rgba(6,35,84,.74) 54%,rgba(6,35,84,.64) 100%),linear-gradient(0deg,rgba(6,35,84,.12),rgba(6,35,84,.12))}
        .store-head:after{content:"";position:absolute;z-index:0;pointer-events:none;width:34vw;height:34vw;min-width:260px;min-height:260px;border:1px solid rgba(210,170,105,.25);border-radius:50%;right:-10vw;bottom:-26vw;box-shadow:0 0 0 32px rgba(210,170,105,.04),0 0 0 68px rgba(210,170,105,.035)}
        .store-head-inner{position:relative;z-index:1}
        .store-eyebrow{display:inline-flex;align-items:center;gap:10px;margin-bottom:20px;color:#f0ca66;font-size:.72rem;font-weight:800;letter-spacing:.2em;text-transform:uppercase}
        .store-eyebrow:before{content:"";width:30px;height:2px;background:var(--red)}
        .store-head h1{max-width:850px;margin-bottom:16px;font-family:Georgia,"Times New Roman",serif;font-size:clamp(2.7rem,7vw,5.6rem);font-weight:500;line-height:.98;letter-spacing:-.045em}
        .store-head p{max-width:610px;color:#d9e5f8;font-size:1.05rem;line-height:1.75}
        .store-main{padding:48px 24px 76px}
        .catalogue-heading{display:flex;align-items:end;justify-content:space-between;gap:18px;margin-bottom:24px}
        .catalogue-heading h2{margin:0;color:var(--navy);font-family:Georgia,"Times New Roman",serif;font-size:clamp(1.8rem,3vw,2.5rem);font-weight:500}
        .catalogue-heading p{margin:7px 0 0;color:#77766f}
        .catalogue-count{color:#77766f;font-size:.83rem;white-space:nowrap}
        .product-grid{grid-template-columns:repeat(4,minmax(0,1fr));gap:18px;max-width:none;align-items:stretch}
        .product-grid--single{grid-template-columns:minmax(0,360px);max-width:360px;margin-inline:auto;justify-content:center}
        .product{display:flex;min-width:0;min-height:100%;flex-direction:column;border:1px solid #dfe6f0;border-radius:16px;background:#fff;box-shadow:0 5px 18px rgba(10,30,66,.045);transition:transform .2s ease,box-shadow .2s ease;animation:catalogue-slide-in .42s both}
        .product:hover{transform:translateY(-3px);box-shadow:0 18px 38px rgba(6,35,84,.11)}
        .product-media{width:100%;aspect-ratio:4/3;min-height:0;height:auto;background:#fff;border-bottom:1px solid #edf1f6}
        .product-media img{width:86%;height:86%;padding:0;object-fit:contain;transition:transform .45s ease}
        .product:hover .product-media img{transform:scale(1.035)}
        .product-media i{color:var(--blue)}
        .product-body{min-width:0;gap:10px;padding:16px}
        .product h2{min-height:2.5em;margin:0;color:var(--navy);font-family:Inter,ui-sans-serif,system-ui,-apple-system,"Segoe UI",sans-serif;font-size:clamp(1rem,1.2vw,1.18rem);font-weight:600;line-height:1.35;letter-spacing:-.015em}
        .product-options-row{display:flex;flex-wrap:wrap;align-items:flex-end;gap:10px;min-width:0;max-width:100%;padding-bottom:4px}
        .product-size-picker{display:grid;flex:0 1 190px;grid-template-columns:1fr;gap:7px;width:190px;max-width:100%}
        .product-size-picker label{color:var(--navy);font-size:.82rem;font-weight:800}
        .product-size-picker select{width:100%;min-width:0;min-height:44px;border:1px solid var(--gold);border-radius:8px;background:var(--paper);font-weight:700}
        .product-description{display:-webkit-box;overflow:hidden;-webkit-box-orient:vertical;-webkit-line-clamp:2;margin:0;color:#64748b;font-size:.82rem;line-height:1.5;white-space:pre-line}
        .product-meta{display:flex;flex:1 1 180px;flex-wrap:wrap;gap:6px;min-width:0;max-width:100%;padding-bottom:0}
        .product-meta span{display:inline-flex;max-width:100%;align-items:center;gap:5px;padding:5px 8px;border:1px solid #e7edf5;border-radius:999px;background:#f8fafc;color:#52627a;font-size:.7rem;overflow-wrap:anywhere}
        .product-available-sizes{display:flex;align-items:center;flex-wrap:wrap;gap:7px}
        .product-available-sizes-label{color:#64748b;font-size:.78rem;font-weight:800}
        .product-available-sizes span[data-available-size]{padding:5px 9px;border:1px solid var(--theme-line,#dbe4f0);border-radius:999px;background:var(--theme-wash,rgba(20,99,214,.12));color:var(--theme-primary,var(--blue));font-size:.76rem;font-weight:800}
        .product-purchase{display:flex;flex-direction:column;align-items:stretch;justify-content:space-between;gap:11px;margin-top:auto;padding-top:13px;border-top:1px solid #edf0f5}
        .product-price-label{margin-bottom:3px;color:#75849a;font-size:.68rem;font-weight:700;text-transform:uppercase;letter-spacing:.08em}
        .price{color:var(--navy);font-size:clamp(1.12rem,1.35vw,1.35rem);font-weight:700;line-height:1.25;letter-spacing:-.015em}
        .stock{margin-top:5px;color:#147a45;font-size:.78rem}
        .stock.in-stock{color:#147a45}
        .stock.out-of-stock{color:#b4233b}
        .quantity{display:grid;grid-template-columns:auto 64px minmax(0,1fr);align-items:center;justify-content:stretch;gap:7px;margin:0;padding:0;border:0}
        .quantity label{color:#52627a;font-size:.76rem}
        .quantity input{width:64px;min-width:0;min-height:40px;padding-inline:8px;border-color:#dbe4f0;border-radius:9px}
        .add-to-cart{min-width:0;min-height:40px;padding-inline:8px;border:1px solid var(--theme-primary,var(--blue));border-radius:9px;background:var(--theme-primary,var(--blue));color:#fff;font-size:.76rem;font-weight:750;white-space:nowrap}
        .add-to-cart:hover{border-color:var(--theme-deep,var(--navy));background:var(--theme-deep,var(--navy));color:#fff}
        .catalogue-pagination{display:grid;grid-template-columns:auto minmax(0,1fr) auto;align-items:center;gap:18px;margin:30px auto 0;padding:17px 20px;border:1px solid var(--theme-line,#dce6f4);border-radius:18px;background:radial-gradient(ellipse at 50% -25%,var(--theme-wash,rgba(20,99,214,.13)),transparent 62%),linear-gradient(115deg,#eef5ff 0%,#fff9eb 52%,#f5f2ff 100%);box-shadow:0 12px 30px rgba(10,30,66,.1)}
        .catalogue-page-link{display:inline-flex;min-height:46px;align-items:center;justify-content:center;gap:9px;padding:10px 17px;border:1px solid var(--theme-primary,var(--navy));border-radius:12px;background:linear-gradient(135deg,var(--theme-primary,var(--navy)),var(--theme-deep,#062354));color:#fff;font-size:.86rem;font-weight:850;text-decoration:none;box-shadow:0 5px 12px rgba(6,35,84,.16);transition:background .18s ease,color .18s ease,transform .18s ease,box-shadow .18s ease}
        .catalogue-page-link:hover{transform:translateY(-2px);border-color:var(--theme-accent,var(--gold));background:var(--theme-accent,var(--gold));color:var(--theme-deep,var(--navy));box-shadow:0 7px 16px var(--theme-wash,rgba(20,99,214,.23))}
        .catalogue-page-link.is-disabled{border-color:#cbd5e1;background:#e8edf4;color:#718096;box-shadow:none;cursor:not-allowed;opacity:.78}
        .catalogue-page-center{display:grid;justify-items:center;gap:9px;min-width:0}
        .catalogue-page-numbers{display:flex;align-items:center;justify-content:center;gap:7px;flex-wrap:wrap}
        .catalogue-page-number{display:grid;min-width:42px;height:42px;place-items:center;padding:0 10px;border:1px solid var(--theme-line,#dbe4f0);border-radius:12px;background:rgba(255,255,255,.92);color:var(--theme-primary,var(--navy));font-size:.88rem;font-weight:900;text-decoration:none;box-shadow:0 2px 5px rgba(10,30,66,.06);transition:transform .18s ease,background .18s ease,color .18s ease,box-shadow .18s ease}
        .catalogue-page-number:hover{transform:translateY(-2px);border-color:var(--theme-primary,var(--navy));background:var(--theme-primary,var(--navy));color:#fff;box-shadow:0 6px 13px var(--theme-wash,rgba(20,99,214,.22))}
        .catalogue-page-number[aria-current=page]{border-color:var(--theme-accent,var(--gold));background:linear-gradient(145deg,var(--theme-accent,var(--gold)),#ffe6a0);color:var(--theme-deep,var(--navy));box-shadow:0 5px 13px var(--theme-wash,rgba(20,99,214,.25)),inset 0 0 0 2px rgba(255,255,255,.45)}
        .catalogue-page-ellipsis{padding:0 3px;color:#697994;font-weight:800}
        .catalogue-page-status{color:#52627a;font-size:.76rem;font-weight:800;text-align:center}
        .catalogue-page-link:focus-visible,.catalogue-page-number:focus-visible{outline:3px solid var(--theme-accent,var(--gold));outline-offset:3px}
        .store-cart-backdrop {
            margin-top: clamp(30px, 5vw, 64px);
            padding: clamp(12px, 2vw, 26px);
            border: 1px solid #c4daf4;
            border-radius: 22px;
            background: #e8f2ff;
        }
        #store-cart{scroll-margin-top:8rem}
        #store-cart:focus-visible { outline: 2px solid #1463d6; outline-offset: 4px; border-radius: 16px; }
        .store-cart-layout{display:grid;grid-template-columns:minmax(0,1fr) minmax(255px,320px);align-items:stretch;gap:clamp(14px,2.4vw,28px)}
        .store-cart-panel,.store-cart-summary{background:#fff;border:1px solid var(--theme-line,#dbe4f0);border-radius:16px;padding:clamp(16px,2.5vw,28px)}
        .store-cart-panel h2,.store-cart-summary h3{color:var(--theme-deep,var(--navy));font-size:clamp(1.25rem,2.4vw,1.8rem);margin:0}
        .store-cart-summary{display:flex;flex-direction:column;border-top:3px solid #1463d6}
        .store-cart-summary h3{font-size:1.15rem}
        .store-cart-summary dl{margin:1rem 0}
        .store-cart-summary dl div{display:flex;justify-content:space-between;align-items:baseline;gap:10px;padding-block:.65rem;border-bottom:1px solid #edf0f5}
        .store-cart-summary dt{font-weight:500}
        .store-cart-summary dd{flex-shrink:0;max-width:100%;margin:0;font-weight:750;text-align:end;overflow-wrap:anywhere}
        .store-cart-summary button{width:100%;min-height:44px;margin-top:auto;background:var(--theme-primary,var(--blue));color:#fff;border:0;border-radius:9px;font-weight:750;padding:.65rem .8rem}
        .store-cart-summary button:disabled{opacity:.55;cursor:not-allowed}
        .store-cart-summary button:hover:not(:disabled){background:var(--theme-deep,var(--navy))}
        .store-cart-row{display:grid;grid-template-columns:clamp(70px,10vw,120px) minmax(0,1fr) auto;align-items:start;gap:clamp(12px,2vw,22px);padding:20px 0;border-bottom:1px solid #edf0f5}
        .store-cart-row:last-child{border-bottom:0;padding-bottom:0}
        .store-cart-items.is-scrollable {
            max-block-size: var(--cart-visible-height);
            overflow-y: auto;
            scrollbar-gutter: stable;
            scrollbar-color: #7ca9e9 #edf5ff;
        }
        .store-cart-items:focus-visible { outline: 2px solid #1463d6; outline-offset: 2px; }
        .store-cart-scroll-hint { margin: 12px 0 0; color: #425c7e; font-size: .82rem; }
        .store-cart-photo{display:grid;place-items:center;aspect-ratio:1;background:var(--theme-paper,#f4f7fb);border-radius:10px;overflow:hidden;color:var(--theme-primary,var(--blue));font-size:1.45rem}
        .store-cart-photo img{width:100%;height:100%;object-fit:contain;padding:5px}
        .store-cart-photo [hidden]{display:none}
        .store-cart-name{margin:0;color:var(--theme-deep,var(--navy));font-size:1.02rem;font-weight:750;overflow-wrap:anywhere}
        .store-cart-unit-price{margin:.32rem 0 .7rem;color:#59677b;font-size:.86rem}
        .store-cart-line-price{color:var(--theme-deep,var(--navy));text-align:end;overflow-wrap:anywhere;font-weight:750}
        .store-cart-controls{display:flex;flex-wrap:wrap;gap:6px 12px;align-items:center}
        .store-cart-stepper{display:inline-flex;border:1px solid var(--theme-line,#ccd7e6);border-radius:9px;overflow:hidden}
        .store-cart-stepper button,.store-cart-stepper input{width:42px;min-height:42px;border:0;background:#fff;color:var(--theme-deep,var(--navy));text-align:center}
        .store-cart-stepper input{width:58px;border-inline:1px solid var(--theme-line,#ccd7e6);appearance:textfield}
        .store-cart-stepper input::-webkit-inner-spin-button,.store-cart-stepper input::-webkit-outer-spin-button{appearance:none;margin:0}
        .store-cart-stepper button:hover:not(:disabled){background:var(--theme-paper,#f4f7fb)}
        .store-cart-stepper button:disabled{opacity:.4}
        .store-cart-stepper :focus-visible{outline:2px solid var(--theme-primary,var(--blue));outline-offset:-2px}
        .store-cart-remove{min-height:42px;padding:0 .25rem;border:0;background:none;color:var(--theme-primary,var(--blue));text-decoration:underline;text-underline-offset:.18em}
        .store-cart-order {
            width: 100%;
            max-width: 1080px;
            margin: clamp(20px, 3vw, 32px) auto 0;
            border: 1px solid var(--theme-line, #dbe4f0);
            border-radius: 18px;
            background: #fff;
            box-shadow: 0 12px 32px rgba(13, 31, 56, .06);
            scroll-margin-top: 8rem;
        }
        .store-cart-order-header {
            display: flex;
            align-items: center;
            gap: 13px;
            padding: 18px 24px;
            border-radius: 17px 17px 0 0;
            background: linear-gradient(108deg, #082756, #1446a0 69%, #1757c6);
            color: #fff;
        }
        .store-cart-order-icon {
            display: grid;
            flex: 0 0 42px;
            height: 42px;
            place-items: center;
            border-radius: 10px;
            background: #fbd35d;
            color: #082756;
        }
        .store-cart-order h3 {
            margin: 0;
            color: #fff;
            font: 750 1.22rem/1.2 system-ui, sans-serif;
        }
        .store-cart-order-header p {
            margin: 4px 0 0;
            color: #eaf2ff;
            font-size: .85rem;
        }
        .store-cart-order-fields {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px 16px;
            padding: 16px 24px;
        }
        .store-cart-order-field {
            display: grid;
            gap: 5px;
            min-width: 0;
            margin: 0;
            color: var(--theme-deep, var(--navy));
            font-size: .84rem;
            font-weight: 700;
        }
        .store-cart-order-field small { color: #536278; font-weight: 500; }
        .store-cart-order-fields .form-control,
        .store-cart-order-fields .form-select {
            min-height: 42px;
            border: 1px solid var(--theme-line, #dbe4f0);
            border-radius: 8px;
            color: #26364d;
            font-size: .92rem;
        }
        .store-cart-order-fields textarea { resize: vertical; }
        .store-cart-order-fields :is(.form-control,.form-select):focus {
            border-color: var(--theme-primary, var(--blue));
            box-shadow: 0 0 0 3px var(--theme-wash, rgba(20, 99, 214, .12));
        }
        .store-cart-order-note, #order-feedback { grid-column: 1 / -1; }
        .store-cart-order-note summary {
            width: fit-content;
            min-height: 32px;
            line-height: 32px;
            color: var(--theme-primary, var(--blue));
            font-size: .86rem;
            font-weight: 700;
            cursor: pointer;
        }
        .store-cart-order-note[open] .form-control { margin-top: 6px; }
        #order-feedback {
            margin: 0;
            color: #334766;
            font-size: .85rem;
        }
        #order-feedback:empty { display: none; }
        #order-feedback[data-state="error"] { color: #a51d34; }
        .store-cart-order-footer {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 12px 18px;
            padding: 14px 24px;
            border-top: 1px solid var(--theme-line, #dbe4f0);
            border-radius: 0 0 17px 17px;
            background: var(--theme-paper, #f5f7fb);
        }
        .store-cart-order-footer small {
            flex: 1 1 240px;
            color: #536278;
            line-height: 1.45;
        }
        .store-cart-order-submit {
            min-height: 44px;
            padding: .55rem 1rem;
            border: 0;
            border-radius: 9px;
            background: #1454c0;
            color: #fff;
            font-size: .87rem;
            font-weight: 750;
        }
        .store-cart-order-submit:hover:not(:disabled) { background: var(--theme-deep, var(--navy)); }
        .store-cart-order-submit:disabled { opacity: .55; cursor: not-allowed; }
        .store-cart-footer-links { display: flex; flex-wrap: wrap; gap: .65rem 1rem; }
        .store-cart-footer-links a { color: #edf5ff; text-underline-offset: .2em; }
        .store-cart-footer-links a:hover, .store-cart-footer-links a:focus-visible { color: #fbd35d; }
        @media(max-width:850px){.store-cart-layout{grid-template-columns:minmax(0,1fr)}}
        @media(max-width:560px) {
            .store-cart-row{grid-template-columns:70px minmax(0,1fr)}
            .store-cart-photo{grid-row:1/3}
            .store-cart-line-price{grid-column:2;text-align:start}
            .store-cart-order, #store-cart { scroll-margin-top: 10rem; }
            .store-cart-order-header, .store-cart-order-fields, .store-cart-order-footer { padding-inline: 16px; }
            .store-cart-order-header, .store-cart-order-footer { padding-block: 12px; }
            .store-cart-order-fields { grid-template-columns: 1fr; gap: 10px 12px; padding-block: 12px; }
            .store-cart-order-fields :is(.form-control,.form-select) { font-size: 1rem; }
            .store-cart-order-submit { width: 100%; }
        }
        @media(min-width:375px) and (max-width:560px) {
            .store-cart-order-fields { grid-template-columns: repeat(2, minmax(0, 1fr)); }
            .store-cart-order-field--wide { grid-column: 1 / -1; }
            .store-cart-order-fields [name="customer_name"]::placeholder { color: transparent; }
        }
        .store-footer{background:var(--navy);color:#d9e5f8;padding:32px 24px}
        .store-footer-inner{align-items:center}
        .store-footer-inner strong{color:#fff}
        .alert{border-radius:3px}
        @keyframes catalogue-slide-in{from{opacity:0;transform:translateX(24px)}to{opacity:1;transform:translateX(0)}}
        @media(max-width:1200px){.product-grid{grid-template-columns:repeat(3,minmax(0,1fr));gap:16px}}
        @media(max-width:900px){.product-grid{grid-template-columns:repeat(2,minmax(0,1fr));max-width:none}.product-grid--single{grid-template-columns:minmax(0,360px);margin-inline:auto}.product-media{aspect-ratio:4/3}.product-body{padding:15px}}
        @media(max-width:576px){.store-nav-inner{align-items:center;flex-direction:row;flex-wrap:wrap;gap:10px}.brand{max-width:43%;min-width:0;font-size:.98rem}.brand span{overflow:hidden;text-overflow:ellipsis;white-space:nowrap}.brand img{width:36px;height:36px}.gallery-nav-links{gap:7px;margin-left:auto}.gallery-nav-links a{font-size:.7rem}.gallery-nav-links a[aria-current=page],.gallery-nav-about{padding:7px}.store-search{width:100%;order:3}.store-search input{min-width:0}.store-search button{padding-inline:.8rem}.store-head{padding:54px 18px}.store-main{padding:34px 16px 52px}.product-grid{grid-template-columns:1fr;gap:16px;max-width:460px;margin-inline:auto}.product-grid--single{grid-template-columns:minmax(0,1fr);max-width:460px}.product-media{aspect-ratio:16/10}.product-body{gap:12px;padding:18px}.product-purchase{align-items:stretch}.quantity{grid-template-columns:auto 72px minmax(0,1fr);gap:9px}.quantity input{width:72px}.add-to-cart{font-size:.82rem}.catalogue-heading{align-items:flex-start;flex-direction:column;gap:8px}.catalogue-count{white-space:normal}.catalogue-pagination{grid-template-columns:repeat(2,minmax(0,1fr));gap:12px;padding:13px}.catalogue-page-center{grid-column:1/-1;grid-row:1;padding-bottom:10px;border-bottom:1px solid rgba(102,124,155,.18)}.catalogue-page-link{min-height:42px;gap:6px;padding:8px 11px;font-size:.8rem}.catalogue-page-numbers{gap:5px}.catalogue-page-number{min-width:38px;height:38px;padding:0 8px;font-size:.82rem}.catalogue-page-status{font-size:.69rem;line-height:1.45}.store-category-nav{align-items:stretch;flex-direction:column}.store-category-nav select{width:100%}}
        @media(prefers-reduced-motion:reduce){*,*:before,*:after{scroll-behavior:auto!important;animation:none!important;transition:none!important}}
    </style>
    <link rel="stylesheet" href="{{ asset('css/storefront-theme.css') }}?v={{ filemtime(public_path('css/storefront-theme.css')) }}">
    @include('layout.partials.footer-styles')
    @include('layout.partials.contrast-adaptation')
</head>
<body data-store-theme="{{ $store->store_theme ?: 'classic' }}">
@php
    $customDomain = request()->routeIs('storefront.custom-domain*');
    $homeUrl = $customDomain ? route('storefront.custom-domain') : route('storefront.catalogue', $store->slug);
    $galleryUrl = $customDomain ? route('storefront.custom-domain.products') : route('storefront.products', $store->slug);
    $aboutUrl = $customDomain ? route('storefront.custom-domain.about') : route('storefront.about', $store->slug);
    $backToGallery = $detailId || $selectedCategoryId || $search !== '';
    $cartCurrency = \App\Support\GeoCurrency::normalizeCurrency((string) $company->currency_code);
@endphp
<nav class="store-nav"><div class="store-nav-inner"><a class="brand" href="{{ $homeUrl }}"><img src="{{ $company->logo ? asset($company->logo) : asset('assets/img/logos.png') }}" alt=""><span>{{ $store->store_name }}</span></a><div class="store-menu">@include('storefront.partials.mobile-menu-button')<div class="gallery-nav-links" id="store-navigation"><a href="{{ $homeUrl }}">Home</a><a href="{{ $galleryUrl }}" aria-current="page">Product Gallery</a><a class="gallery-nav-about" href="{{ $aboutUrl }}">About Us</a></div></div>@include('storefront.partials.cart-link', ['onCartPage' => true])<form class="store-search" method="GET" action="{{ $galleryUrl }}">@if($selectedCategoryId)<input type="hidden" name="category_id" value="{{ $selectedCategoryId }}">@endif<input class="form-control" name="q" value="{{ $search }}" placeholder="Search products"><button class="btn btn-primary" title="Search" aria-label="Search"><i class="fas fa-search"></i></button></form></div></nav>
@include('storefront.partials.mobile-menu-script')
@unless($showProductDetail)
<header class="store-head">
    @if($bannerProduct?->image_url)<img class="store-head-product-image" src="{{ $bannerProduct->image_url }}" alt="" aria-hidden="true" fetchpriority="low">@endif
    <div class="store-head-inner"><span class="store-eyebrow">The official online store</span><h1>{{ $store->store_name }}</h1><p>{{ $store->description ?: 'Explore our full collection and send an order request directly to our team.' }}</p></div>
</header>
@endunless
<main class="store-main{{ $showProductDetail ? ' store-main--detail' : '' }}">
    @if(session('store_order_success'))
        <div class="alert alert-success">
            @if(session('store_order_duplicate'))
                <strong>This order was already received.</strong> No duplicate was created. Your reference is {{ session('store_order_success') }}.
            @else
                <strong>Order received.</strong> Your reference is {{ session('store_order_success') }}. The business will contact you to confirm payment and fulfilment.
            @endif
            @if(session('store_whatsapp_link'))
                <div class="mt-3 d-flex flex-wrap gap-2">
                    <a class="btn btn-success" href="{{ session('store_whatsapp_link') }}" target="_blank" rel="noopener"><i class="fab fa-whatsapp me-2"></i>Send order on WhatsApp</a>
                </div>
            @endif
        </div>
    @endif
    @if($errors->any())<div class="alert alert-danger"><strong>Your order needs attention.</strong><ul class="mb-0 mt-2">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>@endif
    @php
        $orderAction = $customDomain
            ? route('storefront.custom-domain.orders.store')
            : route('storefront.orders.store', $store->slug);
    @endphp
    @if($showProductDetail)
        <nav class="store-product-path" aria-label="Breadcrumb">
            <a class="store-product-path-back" href="{{ $backToGallery ? $galleryUrl : $homeUrl }}">
                <i class="fas fa-arrow-left" aria-hidden="true"></i>
                <span>{{ $backToGallery ? 'Product gallery' : 'Store home' }}</span>
            </a>
            <i class="fas fa-chevron-right store-product-path-divider" aria-hidden="true"></i>
            <span class="store-product-path-current" aria-current="page">{{ $products->first()->name }}</span>
        </nav>
    @elseif($categories->isNotEmpty())
        <div class="store-category-dropdown">
            <details>
                <summary>{{ $selectedCategory?->name ?? 'All categories' }}</summary>
                <div class="store-category-dropdown-options" aria-label="All product categories">
                    <a href="{{ $galleryUrl }}@if($search !== '')?{{ http_build_query(['q' => $search]) }}@endif">
                        <span>All categories</span>
                    </a>
                    @foreach($categories as $category)
                        <a href="{{ $galleryUrl }}?{{ http_build_query(['category_id' => $category->id]) }}" @if($selectedCategoryId === (int) $category->id) aria-current="page" @endif>
                            <span>{{ $category->name }}</span>
                            <span class="store-category-count">{{ $category->products_count }} {{ \Illuminate\Support\Str::plural('item', (int) $category->products_count) }}</span>
                        </a>
                    @endforeach
                </div>
            </details>
        </div>
    @endif
    @unless($showProductDetail)
    <div class="catalogue-heading"><div><h2>{{ $selectedCategory ? $selectedCategory->name : 'Our collection' }}</h2><p>Browse the full catalogue, check stock levels, and order available quantities.</p></div><span class="catalogue-count">{{ $products->total() }} {{ \Illuminate\Support\Str::plural('product', $products->total()) }}</span></div>
    @endunless
    <div class="{{ $showProductDetail ? 'store-product-detail' : 'product-grid'.($products->count() === 1 ? ' product-grid--single' : '') }}">
        @forelse($products as $product)
            @php
                $available = (float) ($product->storefront_available_stock ?? max((float) ($product->stock ?? 0), (float) ($product->stock_quantity ?? 0)));
                $variants = $product->storefront_variants ?? collect([$product]);
                $hasSizeOptions = $variants->count() > 1;
                $displayName = trim($product->name . ($product->variantLabel() !== '' ? ' · ' . $product->variantLabel() : ''));
                $quantityStep = in_array(strtolower($product->stockUnitSymbol()), ['kg','g','litre','liter','l','m']) ? 0.01 : 1;
                $hasBrand = $variants->contains(fn ($variant) => filled($variant->brand));
                $hasSize = $variants->contains(fn ($variant) => filled($variant->fashion_size));
                $hasColor = $variants->contains(fn ($variant) => filled($variant->fashion_color));
                $availableSizes = $variants->pluck('fashion_size')->filter()->unique()->values();
                $coverUrl = $product->storefrontCoverUrl($store);
            @endphp
            <article class="product{{ $showProductDetail ? ' product--detail' : '' }}" style="animation-delay: {{ min($loop->index * 35, 385) }}ms" data-product-id="{{ $product->id }}" data-product-name="{{ $displayName }}" data-product-sku="{{ $product->sku }}" data-product-price="{{ (float) $product->price }}" data-product-max="{{ $available }}" data-product-step="{{ $quantityStep }}" data-product-stock-label="{{ $product->formatStockQuantity($available) }} in stock" data-product-brand="{{ $product->brand }}" data-product-size="{{ $product->fashion_size }}" data-product-color="{{ $product->fashion_color }}" data-cart-image="{{ $coverUrl }}">
                @if($showProductDetail)
                    @include('storefront.partials.product-media')
                @else
                    <a class="product-media" href="{{ $galleryUrl }}?product={{ $product->id }}" aria-label="View {{ $displayName }}">
                        @if($coverUrl)<img src="{{ $coverUrl }}" alt="{{ $displayName }}" loading="lazy">@else<i class="fas fa-box-open" aria-hidden="true"></i>@endif
                        @if($product->storefront_video)<span class="store-card-video"><i class="fas fa-play" aria-hidden="true"></i> Video</span>@endif
                    </a>
                @endif
                <div class="product-body">
                    @if($showProductDetail)
                        <h1>{{ $product->name }}</h1>
                        <div class="price product-price">{{ \App\Support\GeoCurrency::format((float) $product->price, $company->currency_code ?: 'NGN', $company->currency_code ?: 'NGN') }}</div>
                    @else
                        <h2><a href="{{ $galleryUrl }}?product={{ $product->id }}">{{ $product->name }}</a></h2>
                    @endif
                    @if(filled($product->description))
                        <p class="product-description">{{ strip_tags($product->description) }}</p>
                    @endif
                    <div class="product-options-row">
                        @if($hasSizeOptions)
                            <div class="product-size-picker">
                                <label for="variant{{ $product->id }}">{{ $variants->contains(fn ($variant) => filled($variant->fashion_size)) ? 'Choose size' : 'Choose option' }}</label>
                                <select class="form-select product-variant-select" id="variant{{ $product->id }}" aria-label="Choose a size for {{ $product->name }}">
                                    @foreach($variants as $variant)
                                        @php
                                            $variantStock = (float) ($variant->storefront_available_stock ?? max((float) ($variant->stock ?? 0), (float) ($variant->stock_quantity ?? 0)));
                                            $variantName = trim($variant->name . ($variant->variantLabel() !== '' ? ' · ' . $variant->variantLabel() : ''));
                                            $variantOptionLabel = collect([
                                                filled($variant->fashion_size) ? 'Size ' . $variant->fashion_size : null,
                                                $variant->fashion_color,
                                            ])->filter()->implode(' · ');
                                            $variantCover = $variant->storefrontCoverUrl($store);
                                            $variantStep = in_array(strtolower($variant->stockUnitSymbol()), ['kg','g','litre','liter','l','m']) ? 0.01 : 1;
                                        @endphp
                                        <option
                                            value="{{ $variant->id }}"
                                            data-product-name="{{ $variantName }}"
                                            data-product-sku="{{ $variant->sku }}"
                                            data-product-price="{{ (float) $variant->price }}"
                                            data-product-max="{{ $variantStock }}"
                                            data-product-step="{{ $variantStep }}"
                                            data-product-stock-label="{{ $variant->formatStockQuantity($variantStock) }} in stock"
                                            data-product-brand="{{ $variant->brand }}"
                                            data-product-size="{{ $variant->fashion_size }}"
                                            data-product-color="{{ $variant->fashion_color }}"
                                            data-cart-image="{{ $variantCover }}"
                                            @if($showProductDetail) data-product-image="{{ $variantCover }}" @endif
                                            @selected((int) $variant->id === (int) $product->id)
                                        >{{ $variantOptionLabel ?: 'Standard option' }} — {{ $variant->formatStockQuantity($variantStock) }} in stock</option>
                                    @endforeach
                                </select>
                            </div>
                            @if($showProductDetail)
                                <div class="store-variant-buttons" data-variant-buttons hidden>
                                    @foreach(['color' => 'Colour', 'size' => 'Size'] as $field => $label)
                                        @php($values = $variants->pluck('fashion_'.$field)->filter(fn ($value) => filled($value))->unique())
                                        @if($values->isNotEmpty())
                                            <fieldset data-variant-group="{{ $field }}">
                                                <legend>{{ $label }}</legend>
                                                @foreach($values as $value)
                                                    <button type="button" data-variant-value="{{ $value }}" aria-pressed="false">
                                                        @if($field === 'color' && ($variantPhoto = $variants->firstWhere('fashion_color', $value)?->storefrontCoverUrl($store)))
                                                            <img src="{{ $variantPhoto }}" alt="" loading="lazy">
                                                        @endif
                                                        {{ $value }}
                                                    </button>
                                                @endforeach
                                            </fieldset>
                                        @endif
                                    @endforeach
                                </div>
                            @endif
                        @endif
                        <div class="product-meta">
                            @if($hasBrand)<span data-product-meta="brand"><i class="fas fa-tag" aria-hidden="true"></i>Brand: {{ $product->brand }}</span>@endif
                            @if($hasSize)<span data-product-meta="size"><i class="fas fa-ruler" aria-hidden="true"></i>Size: {{ $product->fashion_size }}</span>@endif
                            @if($hasColor)<span data-product-meta="color"><i class="fas fa-palette" aria-hidden="true"></i>Colour: {{ $product->fashion_color }}</span>@endif
                        </div>
                    </div>
                    @if(!$showProductDetail && $hasSizeOptions && $availableSizes->isNotEmpty())
                        <div class="product-available-sizes" aria-label="Available sizes">
                            <span class="product-available-sizes-label">Available sizes:</span>
                            @foreach($availableSizes as $size)
                                <span data-available-size>{{ $size }}</span>
                            @endforeach
                        </div>
                    @endif
                    <div class="product-purchase">
                        <div>
                            @unless($showProductDetail)
                            <div class="product-price-label">Price</div>
                            <div class="price product-price">{{ \App\Support\GeoCurrency::format((float)$product->price, $company->currency_code ?: 'NGN', $company->currency_code ?: 'NGN') }}</div>
                            @endunless
                            <div class="stock product-stock {{ $available > 0 ? 'in-stock' : 'out-of-stock' }}">{{ $product->formatStockQuantity($available) }} in stock</div>
                        </div>
                        <div class="quantity">
                            <label for="qty{{ $product->id }}" class="small fw-bold">Quantity</label>
                            <input id="qty{{ $product->id }}" class="form-control product-quantity" type="number" min="{{ $quantityStep }}" step="{{ $quantityStep }}" max="{{ $available }}" value="1" @disabled($available <= 0)>
                            <button type="button" class="btn btn-outline-primary add-to-cart" aria-label="Add {{ $displayName }} to cart" @disabled($available <= 0)><i class="fas fa-cart-plus me-1" aria-hidden="true"></i>Add to cart</button>
                        </div>
                    </div>
                </div>
            </article>
        @empty
            <div class="alert alert-info grid-column-all">No products are listed yet.</div>
        @endforelse
    </div>
    @if($products->lastPage() > 1)
        <nav class="catalogue-pagination" aria-label="Product pages">
            @if($products->onFirstPage())
                <span class="catalogue-page-link is-disabled" aria-disabled="true"><i class="fas fa-arrow-left" aria-hidden="true"></i> Previous</span>
            @else
                <a class="catalogue-page-link" href="{{ $products->previousPageUrl() }}" rel="prev"><i class="fas fa-arrow-left" aria-hidden="true"></i> Previous</a>
            @endif
            <div class="catalogue-page-center">
                <div class="catalogue-page-numbers" aria-label="Choose a product page">
                    @php($pageStart = max(1, $products->currentPage() - 2))
                    @php($pageEnd = min($products->lastPage(), $products->currentPage() + 2))
                    @if($pageStart > 1)
                        <a class="catalogue-page-number" href="{{ $products->url(1) }}" aria-label="Page 1">1</a>
                        @if($pageStart > 2)<span class="catalogue-page-ellipsis" aria-hidden="true">…</span>@endif
                    @endif
                    @foreach(range($pageStart, $pageEnd) as $page)
                        @if($page === $products->currentPage())
                            <span class="catalogue-page-number" aria-current="page" aria-label="Page {{ $page }}">{{ $page }}</span>
                        @else
                            <a class="catalogue-page-number" href="{{ $products->url($page) }}" aria-label="Page {{ $page }}">{{ $page }}</a>
                        @endif
                    @endforeach
                    @if($pageEnd < $products->lastPage())
                        @if($pageEnd < $products->lastPage() - 1)<span class="catalogue-page-ellipsis" aria-hidden="true">…</span>@endif
                        <a class="catalogue-page-number" href="{{ $products->url($products->lastPage()) }}" aria-label="Page {{ $products->lastPage() }}">{{ $products->lastPage() }}</a>
                    @endif
                </div>
                <span class="catalogue-page-status">Showing {{ $products->firstItem() }}–{{ $products->lastItem() }} of {{ $products->total() }} products · Page {{ $products->currentPage() }} of {{ $products->lastPage() }}</span>
            </div>
            @if($products->hasMorePages())
                <a class="catalogue-page-link" href="{{ $products->nextPageUrl() }}" rel="next">Next <i class="fas fa-arrow-right" aria-hidden="true"></i></a>
            @else
                <span class="catalogue-page-link is-disabled" aria-disabled="true">Next <i class="fas fa-arrow-right" aria-hidden="true"></i></span>
            @endif
        </nav>
    @endif
        <form class="store-cart-backdrop" method="POST" action="{{ $orderAction }}" id="store-order-form" novalidate>
            @csrf
            <input type="hidden" name="order_token" value="{{ $orderToken }}">
            <section id="store-cart" tabindex="-1" aria-labelledby="store-cart-title">
                <div class="store-cart-layout">
                    <div class="store-cart-panel">
                        <h2 id="store-cart-title">Your Cart</h2>
                        <p id="cart-empty" class="text-muted mt-3 mb-0">Your cart is empty. Add products from the collection above.</p>
                        <p id="cart-storage-warning" role="status" hidden></p>
                        <ul id="cart-items" class="store-cart-items list-unstyled mb-0" aria-label="Products in your cart"></ul>
                        <p id="cart-scroll-hint" class="store-cart-scroll-hint" hidden>Scroll to see more products.</p>
                        <template id="cart-item-template">
                            <li class="store-cart-row">
                                <span class="store-cart-photo" aria-hidden="true">
                                    <i class="fas fa-box-open"></i><img loading="lazy" alt="" hidden>
                                </span>
                                <div>
                                    <h3 class="store-cart-name"></h3>
                                    <p class="store-cart-unit-price"></p>
                                    <div class="store-cart-controls">
                                        <div class="store-cart-stepper" role="group" aria-label="Quantity">
                                            <button type="button" data-quantity-change="-1" data-cart-control="decrease">−</button>
                                            <input type="number" inputmode="decimal" class="cart-quantity" data-cart-control="quantity">
                                            <button type="button" data-quantity-change="1" data-cart-control="increase">+</button>
                                        </div>
                                        <button type="button" class="store-cart-remove" data-cart-control="remove">Remove</button>
                                    </div>
                                </div>
                                <strong class="store-cart-line-price"></strong>
                            </li>
                        </template>
                    </div>
                    <aside class="store-cart-summary" aria-labelledby="store-cart-summary-title">
                        <h3 id="store-cart-summary-title">Order summary</h3>
                        <dl aria-live="polite" aria-atomic="true">
                            <div><dt>Products</dt><dd id="cart-product-count">0</dd></div>
                            <div><dt>Estimated subtotal</dt><dd id="cart-total">{{ \App\Support\GeoCurrency::format(0, $company->currency_code ?: 'NGN', $company->currency_code ?: 'NGN') }}</dd></div>
                        </dl>
                        <button type="button" id="cart-continue" disabled>Continue to order details</button>
                    </aside>
                </div>
            </section>
            <div id="cart-hidden-items"></div>
            <section class="store-cart-order" id="store-cart-order" aria-labelledby="store-cart-order-title">
                <header class="store-cart-order-header">
                    <span class="store-cart-order-icon" aria-hidden="true"><i class="fas fa-clipboard-list"></i></span>
                    <div>
                        <h3 id="store-cart-order-title">Order details</h3>
                        <p>Only a phone number is required.</p>
                    </div>
                </header>
                <div class="store-cart-order-fields">
                    <label class="store-cart-order-field">
                        Full name
                        <input class="form-control" name="customer_name" value="{{ old('customer_name') }}" placeholder="Enter full name (optional)" autocomplete="name">
                    </label>
                    <label class="store-cart-order-field">
                        Phone *
                        <input class="form-control" name="customer_phone" value="{{ old('customer_phone') }}" type="tel" autocomplete="tel" required>
                    </label>
                    <label class="store-cart-order-field store-cart-order-field--wide">
                        Payment / collection
                        <select class="form-select" name="payment_method">
                            <option value="pay_on_delivery" @selected(old('payment_method', 'pay_on_delivery') === 'pay_on_delivery')>Pay on delivery</option>
                            <option value="bank_transfer" @selected(old('payment_method') === 'bank_transfer')>Bank transfer after confirmation</option>
                            <option value="pickup" @selected(old('payment_method') === 'pickup')>Pay on pickup</option>
                        </select>
                    </label>
                    <label class="store-cart-order-field store-cart-order-field--wide">
                        <span>Delivery address <small>(optional)</small></span>
                        <textarea class="form-control" name="delivery_address" rows="1" autocomplete="street-address">{{ old('delivery_address') }}</textarea>
                    </label>
                    <details class="store-cart-order-note" @if(filled(old('customer_note')) || $errors->has('customer_note')) open @endif>
                        <summary>Add an order note <span class="visually-hidden">(optional)</span></summary>
                        <textarea class="form-control" name="customer_note" rows="2" aria-label="Order note">{{ old('customer_note') }}</textarea>
                    </details>
                    <p id="order-feedback" role="status" aria-live="polite"></p>
                </div>
                <div class="store-cart-order-footer">
                    <small>{{ $store->fulfilment_note ?: 'The store will confirm payment and delivery after receiving your order.' }}</small>
                    <button class="store-cart-order-submit" id="place-store-order" type="submit" disabled>Place Order &amp; Reserve Stock</button>
                </div>
            </section>
        </form>
</main>
@include('storefront.partials.footer', ['footerLinks' => [
    'Browse products' => $galleryUrl,
    'Your cart' => '#store-cart',
    'Order details' => '#store-cart-order',
]])
@if($showProductDetail)<script src="{{ asset('js/storefront-media.js') }}?v={{ filemtime(public_path('js/storefront-media.js')) }}"></script>@endif
<script>
    (() => {
        const key = 'smartprobook-cart-{{ $store->slug }}';
        const cart = new Map();
        const cartSection = document.getElementById('store-cart');
        const cartBadge = document.getElementById('cart-count');
        const rows = document.getElementById('cart-items');
        const scrollHint = document.getElementById('cart-scroll-hint');
        const hiddenItems = document.getElementById('cart-hidden-items');
        const itemTemplate = document.getElementById('cart-item-template');
        const continueButton = document.getElementById('cart-continue');
        const orderDetails = document.getElementById('store-cart-order');
        const empty = document.getElementById('cart-empty');
        const submit = document.getElementById('place-store-order');
        const orderForm = document.getElementById('store-order-form');
        const orderFeedback = document.getElementById('order-feedback');
        const currency = @json($cartCurrency);
        const storageWarning = document.getElementById('cart-storage-warning');
        const phone = orderForm.querySelector('[name="customer_phone"]');
        let submitting = false;

        continueButton.addEventListener('click', () => {
            orderDetails.scrollIntoView({ block: 'start' });
            phone.focus({ preventScroll: true });
        });
        phone.addEventListener('input', () => {
            if (phone.hasAttribute('aria-invalid') && phone.value.trim()) {
                phone.removeAttribute('aria-invalid');
                orderFeedback.textContent = '';
            }
        });
        function warnStorage(error) {
            console.warn('Store cart could not access browser storage.', error);
            storageWarning.textContent = 'Your cart works on this page, but cannot be saved on this device. It may be lost if you leave or refresh.';
            storageWarning.hidden = false;
        }
        orderForm?.addEventListener('submit', (event) => {
            if (submitting) {
                event.preventDefault();
                return;
            }
            if (cart.size === 0) {
                event.preventDefault();
                orderFeedback.dataset.state = 'error';
                orderFeedback.textContent = 'Add at least one available product to your cart before placing an order.';
                orderFeedback.scrollIntoView({ behavior: 'smooth', block: 'center' });
                return;
            }
            if (!phone.value.trim()) {
                event.preventDefault();
                phone.setAttribute('aria-invalid', 'true');
                orderFeedback.dataset.state = 'error';
                orderFeedback.textContent = 'Enter your phone number so the store can confirm your order.';
                phone.focus();
                return;
            }
            submitting = true;
            delete orderFeedback.dataset.state;
            orderFeedback.textContent = 'Submitting your order…';
            submit.disabled = true;
            submit.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i>Submitting order...';
        });
        const products = new Map();
        function productData(element) {
            return {
                id: element.dataset.productId || element.value,
                name: element.dataset.productName || '',
                sku: element.dataset.productSku || '',
                price: Number(element.dataset.productPrice) || 0,
                max: Number(element.dataset.productMax) || 0,
                step: Number(element.dataset.productStep) || 1,
                stockLabel: element.dataset.productStockLabel || '',
                brand: element.dataset.productBrand || '',
                size: element.dataset.productSize || '',
                color: element.dataset.productColor || '',
                image: element.dataset.productImage || '',
                thumbnail: element.dataset.cartImage || ''
            };
        }
        document.querySelectorAll('[data-product-id]').forEach((article) => {
            const product = productData(article);
            products.set(String(product.id), product);
            article.querySelectorAll('.product-variant-select option').forEach((option) => {
                const variant = productData(option);
                products.set(String(variant.id), variant);
            });
        });
        let moneyFormatter;
        try {
            moneyFormatter = new Intl.NumberFormat(undefined, { style: 'currency', currency });
        } catch {
            // Legacy workspaces may have saved a currency label instead of an ISO code.
        }
        const formatMoney = (value) => moneyFormatter
            ? moneyFormatter.format(value)
            : `${currency} ${Number(value).toFixed(2)}`;

        function updateVariantCard(article, product) {
            article.dataset.productId = product.id;
            article.dataset.productName = product.name;
            article.dataset.productSku = product.sku;
            article.dataset.productPrice = String(product.price);
            article.dataset.productMax = String(product.max);
            article.dataset.productStep = String(product.step);
            article.dataset.productStockLabel = product.stockLabel;
            article.dataset.productBrand = product.brand;
            article.dataset.productSize = product.size;
            article.dataset.productColor = product.color;

            const price = article.querySelector('.product-price');
            const stock = article.querySelector('.product-stock');
            const quantity = article.querySelector('.product-quantity');
            const addButton = article.querySelector('.add-to-cart');
            if (price) price.textContent = formatMoney(product.price);
            if (stock) {
                stock.textContent = product.stockLabel;
                stock.classList.toggle('in-stock', product.max > 0);
                stock.classList.toggle('out-of-stock', product.max <= 0);
            }
            if (quantity) {
                quantity.min = String(product.step);
                quantity.step = String(product.step);
                quantity.max = String(product.max);
                quantity.value = String(Math.min(product.max || product.step, Math.max(product.step, Number(quantity.value) || product.step)));
                quantity.disabled = product.max <= 0;
            }
            if (addButton) {
                addButton.disabled = product.max <= 0;
                addButton.setAttribute('aria-label', `Add ${product.name} to cart`);
            }
            article.querySelectorAll('[data-product-meta]').forEach((meta) => {
                const labels = {
                    brand: product.brand ? `Brand: ${product.brand}` : '',
                    size: product.size ? `Size: ${product.size}` : '',
                    color: product.color ? `Colour: ${product.color}` : ''
                };
                const label = labels[meta.dataset.productMeta] || '';
                const icon = meta.querySelector('i');
                meta.hidden = !label;
                meta.replaceChildren(...(icon ? [icon, document.createTextNode(` ${label}`)] : [document.createTextNode(label)]));
            });
        }

        document.querySelectorAll('.product-variant-select').forEach((select) => {
            const article = select.closest('[data-product-id]');
            const initialProduct = products.get(String(select.value));
            const controls = article?.querySelector('[data-variant-buttons]');
            const gallery = article?.querySelector('[data-store-media]');
            const options = [...select.options].map(productData);
            const groups = [...(controls?.querySelectorAll('[data-variant-group]') || [])];
            const choicesAreComplete = options.every((option) => groups.some((group) => option[group.dataset.variantGroup]))
                && new Set(options.map((option) => JSON.stringify([option.color, option.size]))).size === options.length;
            if (groups.length && choicesAreComplete) {
                controls.hidden = false;
                select.closest('.product-size-picker').hidden = true;
                article.classList.add('has-variant-buttons');
            }

            function syncChoices(product) {
                groups.forEach((group) => {
                    const field = group.dataset.variantGroup;
                    group.querySelectorAll('[data-variant-value]').forEach((button) => {
                        const value = button.dataset.variantValue;
                        button.setAttribute('aria-pressed', String(product[field] === value));
                        button.disabled = field === 'size' && !options.some((option) => option.size === value && option.color === product.color);
                    });
                });
            }

            if (article && initialProduct) {
                updateVariantCard(article, initialProduct);
                syncChoices(initialProduct);
            }
            controls?.addEventListener('click', (event) => {
                const button = event.target.closest('[data-variant-value]');
                if (!button) return;
                const field = button.closest('[data-variant-group]').dataset.variantGroup;
                const matches = options.filter((option) => option[field] === button.dataset.variantValue);
                const current = products.get(String(select.value));
                const choice = field === 'color'
                    ? (matches.find((option) => option.size === current.size && option.max > 0)
                        || matches.find((option) => option.max > 0) || matches.find((option) => option.size === current.size) || matches[0])
                    : matches.find((option) => option.color === current.color);
                if (choice) {
                    select.value = choice.id;
                    select.dispatchEvent(new Event('change'));
                }
            });
            select.addEventListener('change', () => {
                const product = products.get(String(select.value));
                if (article && product) {
                    updateVariantCard(article, product);
                    syncChoices(product);
                    gallery?.dispatchEvent(new CustomEvent('storefront:variant', { detail: { image: product.image } }));
                }
            });
        });

        try {
            const saved = JSON.parse(localStorage.getItem(key) || '[]');
            (Array.isArray(saved) ? saved : []).forEach((item) => {
                if (!item || typeof item !== 'object') return;
                const current = products.get(String(item.id));
                if (current) item = { ...item, ...current };
                item.step = Number(item.step) > 0 ? Number(item.step) : 1;
                if (item.id && Number(item.quantity) > 0 && Number(item.max) > 0) {
                    item.max = Number(item.max);
                    item.quantity = Math.min(Number(item.quantity), item.max);
                    item.price = Number(item.price) || 0;
                    cart.set(String(item.id), item);
                }
            });
        } catch (error) {
            warnStorage(error);
        }

        function fitCartRows() {
            if (!rows.classList.contains('is-scrollable')) return;

            const height = rows.children[0].getBoundingClientRect().height
                + rows.children[1].getBoundingClientRect().height;
            rows.style.setProperty('--cart-visible-height', `${height}px`);
        }

        const cartRowObserver = typeof ResizeObserver === 'function' ? new ResizeObserver(fitCartRows) : null;
        if (!cartRowObserver) window.addEventListener('resize', fitCartRows);

        function renderCart(revealId) {
            const focusedControl = document.activeElement?.dataset.cartControl;
            const focusedItem = document.activeElement?.closest('[data-cart-item]');
            const focusedIndex = [...rows.children].indexOf(focusedItem);
            const previousScroll = rows.scrollTop;
            cartRowObserver?.disconnect();
            rows.replaceChildren();
            hiddenItems.replaceChildren();
            let total = 0;
            let count = 0;
            let revealRow;

            cart.forEach((item, id) => {
                const lineTotal = item.price * item.quantity;
                total += lineTotal;
                count += item.quantity;

                const row = itemTemplate.content.firstElementChild.cloneNode(true);
                row.dataset.cartItem = id;
                row.querySelector('.store-cart-name').textContent = item.name;
                row.querySelector('.store-cart-unit-price').textContent = `${formatMoney(item.price)} each`;
                row.querySelector('.store-cart-line-price').textContent = formatMoney(lineTotal);
                const photo = row.querySelector('img');
                const placeholder = row.querySelector('.store-cart-photo i');
                const thumbnail = item.thumbnail || item.image;
                if (thumbnail) {
                    photo.addEventListener('error', () => {
                        photo.hidden = true;
                        placeholder.hidden = false;
                    }, { once: true });
                    photo.src = thumbnail;
                    photo.hidden = false;
                    placeholder.hidden = true;
                }

                const quantity = row.querySelector('.cart-quantity');
                const minimum = Math.min(item.step, item.max);
                quantity.setAttribute('aria-label', `Quantity for ${item.name}`);
                quantity.min = minimum;
                quantity.step = item.step;
                quantity.max = item.max;
                quantity.value = item.quantity;

                const changeQuantity = (value) => {
                    item.quantity = Math.min(item.max, Math.max(minimum, Number(value.toFixed(6))));
                    persistAndRender();
                };
                quantity.addEventListener('change', () => changeQuantity(Number(quantity.value) || minimum));
                row.querySelectorAll('[data-quantity-change]').forEach((button) => {
                    const direction = Number(button.dataset.quantityChange);
                    button.disabled = direction < 0 ? item.quantity <= minimum : item.quantity >= item.max;
                    button.setAttribute('aria-label', `${direction < 0 ? 'Decrease' : 'Increase'} quantity for ${item.name}`);
                    button.addEventListener('click', () => changeQuantity(item.quantity + item.step * direction));
                });

                const remove = row.querySelector('.store-cart-remove');
                remove.setAttribute('aria-label', `Remove ${item.name}`);
                remove.addEventListener('click', () => {
                    cart.delete(id);
                    persistAndRender();
                });
                rows.append(row);
                if (id === revealId) revealRow = row;

                const hidden = document.createElement('input');
                hidden.type = 'hidden';
                hidden.name = `items[${id}]`;
                hidden.value = String(item.quantity);
                hiddenItems.append(hidden);
            });

            const scrollable = cart.size > 2;
            rows.classList.toggle('is-scrollable', scrollable);
            scrollHint.hidden = !scrollable;
            if (scrollable) {
                rows.tabIndex = 0;
                rows.setAttribute('aria-describedby', scrollHint.id);
                fitCartRows();
                cartRowObserver?.observe(rows.children[0]);
                cartRowObserver?.observe(rows.children[1]);
                rows.scrollTop = previousScroll;
                if (revealRow) {
                    const viewport = rows.getBoundingClientRect();
                    const item = revealRow.getBoundingClientRect();
                    if (item.top < viewport.top) rows.scrollTop += item.top - viewport.top;
                    else if (item.bottom > viewport.bottom) rows.scrollTop += item.bottom - viewport.bottom;
                }
            } else {
                rows.removeAttribute('tabindex');
                rows.removeAttribute('aria-describedby');
                rows.style.removeProperty('--cart-visible-height');
            }

            empty.hidden = cart.size > 0;
            continueButton.disabled = cart.size === 0;
            submit.disabled = submitting || cart.size === 0;
            document.getElementById('cart-product-count').textContent = String(cart.size);
            document.getElementById('cart-total').textContent = formatMoney(total);
            cartBadge.textContent = String(Number(count.toFixed(6)));
            cartBadge.hidden = count <= 0;

            if (focusedControl && focusedItem) {
                const current = [...rows.children].find((row) => row.dataset.cartItem === focusedItem.dataset.cartItem);
                const control = current?.querySelector(`[data-cart-control="${focusedControl}"]:enabled`)
                    || current?.querySelector('.cart-quantity')
                    || rows.children[Math.min(focusedIndex, rows.children.length - 1)]?.querySelector('.store-cart-remove');
                if (control) control.focus({ preventScroll: true });
                else {
                    empty.tabIndex = -1;
                    empty.focus({ preventScroll: true });
                }
            }
        }

        function persistAndRender(revealId) {
            try {
                localStorage.setItem(key, JSON.stringify(Array.from(cart.values())));
            } catch (error) {
                warnStorage(error);
            }
            renderCart(revealId);
        }

        document.querySelectorAll('.add-to-cart').forEach((button) => {
            button.addEventListener('click', () => {
                const article = button.closest('[data-product-id]');
                const item = products.get(article.dataset.productId);
                if (!item || item.max <= 0) return;

                const quantity = Math.max(item.step, Number(article.querySelector('.product-quantity').value) || item.step);
                const existing = cart.get(item.id);
                cart.set(item.id, { ...item, quantity: Math.min(item.max, Number(((existing?.quantity || 0) + quantity).toFixed(6))) });
                persistAndRender(item.id);
                cartSection.scrollIntoView({ block: 'start' });
                cartSection.focus({ preventScroll: true });
            });
        });

        @if(session('store_order_success'))
            try {
                localStorage.removeItem(key);
            } catch (error) {
                warnStorage(error);
            }
            cart.clear();
        @endif
        renderCart();
    })();

    if('serviceWorker' in navigator){window.addEventListener('load',()=>navigator.serviceWorker.register('/pwa-sw.js').catch(()=>{}));}
</script>
@include('storefront.partials.enquiry-chat')
</body></html>
