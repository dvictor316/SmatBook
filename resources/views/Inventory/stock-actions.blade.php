<?php $page = 'stock-actions'; ?>
@extends('layout.mainlayout')

@section('content')
<div class="page-wrapper stock-actions-page">
    <div class="content container-fluid">
        <div class="stock-actions-heading mb-4">
            <div>
                <span class="stock-actions-eyebrow">INVENTORY</span>
                <h3 class="mb-1">Stock Management</h3>
                <p class="text-muted mb-0">Choose what you want to do with your stock.</p>
            </div>
            @if(!empty($activeBranch['name']))
                <span class="stock-actions-branch"><i class="fas fa-code-branch me-2"></i>{{ $activeBranch['name'] }}</span>
            @endif
        </div>

        @if(session('success'))<div class="alert alert-success">{{ session('success') }}</div>@endif
        @if(session('error'))<div class="alert alert-danger">{{ session('error') }}</div>@endif

        <div class="stock-actions-grid">
            <a href="{{ $adjustmentUrl }}" class="stock-action-card stock-action-card--adjust">
                <span class="stock-action-icon"><i class="fas fa-sliders"></i></span>
                <span class="stock-action-copy">
                    <strong>Stock Adjustment</strong>
                    <span>Set a physical count or increase or decrease stock for one or more items.</span>
                </span>
                <span class="stock-action-arrow"><i class="fas fa-arrow-right"></i></span>
            </a>

            <a href="{{ $movementsUrl }}" class="stock-action-card stock-action-card--movements">
                <span class="stock-action-icon"><i class="fas fa-arrow-right-arrow-left"></i></span>
                <span class="stock-action-copy">
                    <strong>Stock Movements</strong>
                    <span>Review stock coming in and going out, with dates and references.</span>
                </span>
                <span class="stock-action-arrow"><i class="fas fa-arrow-right"></i></span>
            </a>
        </div>

        <a href="{{ $reportUrl }}" class="stock-report-link"><i class="fas fa-chart-column me-2"></i>View warehouse stock report</a>
    </div>
</div>

<style>
    .stock-actions-page { background: #f5f7fb; min-height: calc(100vh - 70px); }
    .stock-actions-heading { display:flex; align-items:flex-end; justify-content:space-between; gap:1rem; }
    .stock-actions-heading h3 { color:#152b4d; font-weight:800; letter-spacing:-.025em; }
    .stock-actions-eyebrow { display:block; color:#4269a5; font-size:.7rem; font-weight:800; letter-spacing:.12em; margin-bottom:.35rem; }
    .stock-actions-branch { display:inline-flex; align-items:center; border:1px solid #dce5f1; border-radius:999px; padding:.55rem .85rem; background:#fff; color:#34516f; font-size:.82rem; font-weight:700; }
    .stock-actions-grid { display:grid; grid-template-columns:repeat(2,minmax(0,1fr)); gap:1rem; max-width:960px; }
    .stock-action-card { display:grid; grid-template-columns:3rem minmax(0,1fr) 2rem; align-items:center; gap:1rem; min-height:145px; padding:1.3rem 1.4rem; border:1px solid #e0e7f0; border-radius:16px; background:#fff; color:#182d4a; text-decoration:none; box-shadow:0 8px 24px rgba(22,45,78,.05); transition:transform .15s ease, box-shadow .15s ease, border-color .15s ease; }
    .stock-action-card:hover { color:#182d4a; border-color:#b9cce6; box-shadow:0 12px 30px rgba(22,45,78,.1); transform:translateY(-2px); }
    .stock-action-icon { display:grid; place-items:center; width:3rem; height:3rem; border-radius:12px; background:#eaf1ff; color:#2456a6; font-size:1.1rem; }
    .stock-action-card--movements .stock-action-icon { background:#e8f7f1; color:#16815d; }
    .stock-action-copy { display:grid; gap:.35rem; }
    .stock-action-copy strong { font-size:1.05rem; font-weight:800; }
    .stock-action-copy span { max-width:36rem; color:#68788c; font-size:.86rem; line-height:1.45; }
    .stock-action-arrow { color:#8595a9; text-align:right; }
    .stock-report-link { display:inline-flex; align-items:center; margin-top:1.2rem; padding:.65rem .1rem; color:#4269a5; font-size:.85rem; font-weight:700; text-decoration:none; }
    .stock-report-link:hover { color:#183e7a; text-decoration:underline; }
    @media(max-width:767.98px) {
        .stock-actions-heading { align-items:flex-start; flex-direction:column; }
        .stock-actions-grid { grid-template-columns:1fr; gap:.75rem; }
        .stock-action-card { grid-template-columns:2.7rem minmax(0,1fr) 1.4rem; gap:.8rem; min-height:112px; padding:1rem; border-radius:14px; }
        .stock-action-icon { width:2.7rem; height:2.7rem; }
        .stock-action-copy strong { font-size:.95rem; }
        .stock-action-copy span { font-size:.8rem; }
    }
</style>
@endsection
