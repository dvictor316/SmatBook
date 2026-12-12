
@extends('layout.mainlayout')

@section('content')
@php
    $products = $products ?? collect();
    $productRows = $productRows ?? collect();
    $transferProductsSearchUrl = $transferProductsSearchUrl ?? route('inventory.transfer-products.search');
    $hasProductRows = isset($hasProductRows) ? (bool) $hasProductRows : ($productRows->count() > 0);
    $categories = $categories ?? collect();
    $availableBranches = $availableBranches ?? [];
    $activeBranch = $activeBranch ?? [];
    $stockTransferEnabled = $stockTransferEnabled ?? false;
    $branchOptions = $availableBranches;
    $showStockTransferModal = $stockTransferEnabled && count($branchOptions) > 1;
    $inventoryUser = auth()->user();
    $canBulkEditProducts = $inventoryUser && (
        $inventoryUser->isSuperAdmin()
        || ($inventoryUser->permissions_override === null && ($inventoryUser->hasRole('administrator') || $inventoryUser->hasRole('admin')))
        || $inventoryUser->hasPermissionTo('inventory.products.edit')
    );
    $productRowsForView = collect($productRows)->values();
    $branchOptionsForView = array_values($branchOptions);
    $transferSourceBranchId = (string) old('from_branch_id', $activeBranch['id'] ?? '');
    $transferDestinationBranchId = (string) old('to_branch_id', '');
    $showBranchRemoveAction = ($activeBranch['scope'] ?? 'branch') !== 'all' && !empty($activeBranch['id']);
    if ($transferDestinationBranchId === $transferSourceBranchId) {
        $transferDestinationBranchId = '';
    }
    $piecesPerCarton = 0;
    $piecesPerRoll = 0;
    $rollsPerCarton = 0;
@endphp
<style>
    /* Hide default DataTables buttons as we trigger them via our custom dropdown */
    .dt-buttons { display: none !important; }

    .product-action-trigger {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        padding: 0.2rem;
        border: 1px solid transparent;
        border-radius: 0.4rem;
        background: transparent;
        color: #475569;
        font-size: 0.875rem;
        font-weight: 600;
        text-decoration: none;
        box-shadow: none;
        transition: background-color 0.15s ease, border-color 0.15s ease, color 0.15s ease;
    }

    .product-action-trigger:hover,
    .product-action-trigger:focus {
        background: #f1f5f9;
        color: #1e293b;
        border-color: #e2e8f0;
    }

    .product-action-menu {
        min-width: 11rem;
        border: 0;
        border-radius: 1rem;
        box-shadow: 0 18px 40px rgba(15, 23, 42, 0.14);
        overflow: hidden;
    }

    .product-action-menu .dropdown-item {
        display: flex;
        align-items: center;
        gap: 0.65rem;
        padding: 0.8rem 1rem;
        font-weight: 600;
    }

    .product-action-menu .dropdown-item.text-danger {
        background: #fff7f7;
    }

    @media (max-width: 767.98px) {
        .product-action-trigger {
            width: 100%;
            justify-content: center;
            padding: 0.7rem 0.95rem;
        }
    }

    .product-thumb-empty {
        width: 42px;
        height: 42px;
        border-radius: 8px;
        background: #eef2ff;
        color: #4f46e5;
        display: inline-flex;
        align-items: center;
        justify-content: center;
        margin-right: 0.5rem;
        font-size: 0.9rem;
    }

    .product-thumb-img {
        width: 42px;
        height: 42px;
        object-fit: cover;
        background: #eef2ff;
    }

    #importProductsModal .modal-content > form {
        display: flex;
        flex: 1 1 auto;
        flex-direction: column;
        min-height: 0;
    }

    #importProductsModal .modal-body {
        min-height: 0;
        scrollbar-width: thin;
        scrollbar-color: #54749d #edf2f7;
    }

    #importProductsModal .modal-body::-webkit-scrollbar {
        width: 10px;
    }

    #importProductsModal .modal-body::-webkit-scrollbar-track {
        background: #edf2f7;
    }

    #importProductsModal .modal-body::-webkit-scrollbar-thumb {
        background: #54749d;
        border-radius: 6px;
    }

    .inventory-toolbar {
        display: grid;
        grid-template-columns: repeat(3, minmax(0, 1fr));
        gap: 0.5rem 0.65rem;
        justify-content: stretch;
        align-items: center;
        max-width: 100%;
    }

    .inventory-toolbar-card {
        margin-bottom: 0.6rem !important;
    }

    .inventory-toolbar-card > .card-body {
        padding: 0.6rem 0.75rem;
    }

    .inventory-page-title {
        margin: 0 0 0.45rem;
    }

    .inventory-page-title h4 {
        font-size: 1rem;
        white-space: nowrap;
    }

    .inventory-search-form {
        min-width: 0;
        width: 100%;
        max-width: none;
    }

    .inventory-search-form .form-control {
        min-height: 36px;
        font-size: 0.86rem;
    }

    .inventory-search-form .btn {
        min-width: 40px;
        min-height: 36px;
        padding: 0.25rem 0.6rem;
        border-radius: 0.55rem;
        margin-left: -1px;
    }

    .inventory-toolbar .dropdown {
        position: relative;
    }

    .inventory-toolbar .dropdown-menu {
        z-index: 1085;
        min-width: 230px;
        box-shadow: 0 14px 34px rgba(15, 23, 42, 0.16);
    }

    .inventory-tool-btn {
        min-height: 36px;
        font-weight: 600;
        border-radius: 0.55rem;
        padding: 0.25rem 0.65rem;
        width: 100%;
        justify-content: center;
        white-space: nowrap;
        font-size: 0.83rem;
        line-height: 1.2;
    }

    .inventory-toolbar .dropdown-toggle.inventory-tool-btn {
        padding-right: 0.9rem;
    }

    .inventory-toolbar .dropdown > .inventory-tool-btn,
    .desktop-add-product-trigger.inventory-tool-btn {
        display: inline-flex;
        align-items: center;
        gap: 0.35rem;
    }

    .inventory-toolbar-primary {
        grid-column: 1 / 2;
        grid-row: 1;
    }

    .inventory-toolbar-print {
        grid-column: 2 / 3;
        grid-row: 1;
    }

    .inventory-toolbar-export {
        grid-column: 3 / 4;
        grid-row: 1;
    }

    .inventory-toolbar-import {
        grid-column: 1 / 2;
        grid-row: 3;
    }

    .inventory-toolbar-bulk-edit {
        grid-column: 2 / 4;
        grid-row: 3;
    }

    .inventory-toolbar-damages {
        grid-column: 1 / 2;
        grid-row: 2;
    }

    .inventory-toolbar-add {
        grid-column: 2 / 3;
        grid-row: 2;
    }

    .inventory-toolbar-transfer {
        grid-column: 3 / 4;
        grid-row: 2;
    }

    .inventory-toolbar-clear {
        grid-column: 1 / -1;
        grid-row: 4;
    }

    .inventory-bulk-bar {
        display: none;
        align-items: center;
        gap: 0.75rem;
        padding: 0.75rem 1rem;
        border: 1px solid #fecaca;
        border-radius: 12px;
        background: #fff7f7;
        color: #991b1b;
        margin-bottom: 1rem;
    }

    .inventory-bulk-bar.is-visible {
        display: flex;
    }

    .inventory-select-cell {
        width: 44px;
        text-align: center;
    }

    .inventory-select-cell .form-check-input {
        cursor: pointer;
        width: 1.05rem;
        height: 1.05rem;
    }

    .inventory-table-shell {
        max-height: none;
        min-height: 0;
        overflow: visible;
        overscroll-behavior: auto;
    }

    .inventory-table-shell thead th {
        position: static;
        z-index: auto;
        background: #f8fafc;
        box-shadow: inset 0 -1px 0 #e5e7eb;
        vertical-align: middle;
        white-space: nowrap;
        line-height: 1.1;
    }

    #products-table {
        width: 100% !important;
        min-width: 100% !important;
        table-layout: fixed;
        font-size: 0.68rem;
    }

    #products-table th,
    #products-table td {
        padding: 0.22rem 0.24rem;
        vertical-align: middle;
        overflow-wrap: anywhere;
        line-height: 1.15;
    }

    #products-table thead th {
        padding: 0.26rem 0.85rem 0.26rem 0.24rem;
        font-size: 0.58rem;
        font-weight: 500;
        letter-spacing: 0.01em;
    }

    #products-table th:nth-child(1),
    #products-table th:nth-child(10) {
        padding-right: 0.4rem;
    }

    #products-table.dataTable > thead .sorting:before,
    #products-table.dataTable > thead .sorting:after,
    #products-table.dataTable > thead .sorting_asc:before,
    #products-table.dataTable > thead .sorting_asc:after,
    #products-table.dataTable > thead .sorting_desc:before,
    #products-table.dataTable > thead .sorting_desc:after,
    #products-table.dataTable > thead .sorting_asc_disabled:before,
    #products-table.dataTable > thead .sorting_asc_disabled:after,
    #products-table.dataTable > thead .sorting_desc_disabled:before,
    #products-table.dataTable > thead .sorting_desc_disabled:after {
        top: 50%;
        right: 0.3rem;
        bottom: auto;
        color: #94a3b8;
        font-size: 8px;
        line-height: 1;
        opacity: 1;
    }

    #products-table.dataTable > thead .sorting:before,
    #products-table.dataTable > thead .sorting_asc:before,
    #products-table.dataTable > thead .sorting_desc:before,
    #products-table.dataTable > thead .sorting_asc_disabled:before,
    #products-table.dataTable > thead .sorting_desc_disabled:before {
        transform: translateY(-85%);
    }

    #products-table.dataTable > thead .sorting:after,
    #products-table.dataTable > thead .sorting_asc:after,
    #products-table.dataTable > thead .sorting_desc:after,
    #products-table.dataTable > thead .sorting_asc_disabled:after,
    #products-table.dataTable > thead .sorting_desc_disabled:after {
        transform: translateY(15%);
    }

    #products-table.dataTable > thead .sorting_asc:before,
    #products-table.dataTable > thead .sorting_desc:after {
        color: #0f3a8a;
    }

    #products-table.dataTable > thead .sorting_asc:after,
    #products-table.dataTable > thead .sorting_desc:before {
        color: #cbd5e1;
    }

    #products-table th:nth-child(1), #products-table td:nth-child(1) { width: 3%; }
    #products-table th:nth-child(2), #products-table td:nth-child(2) { width: 4%; }
    #products-table th:nth-child(3), #products-table td:nth-child(3) { width: 25%; }
    #products-table th:nth-child(4), #products-table td:nth-child(4) { width: 10%; }
    #products-table th:nth-child(5), #products-table td:nth-child(5) { width: 8%; }
    #products-table th:nth-child(6), #products-table td:nth-child(6) { width: 16%; }
    #products-table th:nth-child(7), #products-table td:nth-child(7) { width: 8%; }
    #products-table th:nth-child(8), #products-table td:nth-child(8) { width: 10%; }
    #products-table th:nth-child(9), #products-table td:nth-child(9) { width: 9%; }
    #products-table th:nth-child(10),
    #products-table td:nth-child(10) {
        width: 7%;
        min-width: 48px;
        position: static;
    }

    #products-table thead th:nth-child(10) {
        z-index: 5;
        background: #f8fafc;
    }

    #products-table tbody td:nth-child(10) {
        z-index: auto;
    }

    #products-table th:nth-child(1),
    #products-table td:nth-child(1),
    #products-table th:nth-child(2),
    #products-table td:nth-child(2),
    #products-table th:nth-child(5),
    #products-table td:nth-child(5),
    #products-table th:nth-child(7),
    #products-table td:nth-child(7),
    #products-table th:nth-child(10),
    #products-table td:nth-child(10) {
        text-align: center;
    }

    #products-table th:nth-child(8),
    #products-table td:nth-child(8),
    #products-table th:nth-child(9),
    #products-table td:nth-child(9) {
        text-align: right;
    }

    #products-table th:nth-child(3),
    #products-table td:nth-child(3) {
        text-align: left;
    }

    #products-table th:nth-child(4),
    #products-table td:nth-child(4),
    #products-table th:nth-child(5),
    #products-table td:nth-child(5),
    #products-table th:nth-child(6),
    #products-table td:nth-child(6),
    #products-table th:nth-child(7),
    #products-table td:nth-child(7) {
        text-align: center;
    }

    #products-table td:nth-child(4),
    #products-table td:nth-child(5),
    #products-table td:nth-child(5) .badge {
        font-size: 0.74rem;
    }

    #products-table td:nth-child(3) > .d-flex {
        min-width: 0;
        max-width: 100%;
        align-items: center;
        overflow: hidden;
    }

    #products-table td:nth-child(3) > .d-flex > div {
        min-width: 0;
    }

    #products-table td:nth-child(3) .fw-bold,
    #products-table td:nth-child(3) small {
        display: block;
        overflow-wrap: anywhere;
    }

    #products-table td:nth-child(3) .fw-bold {
        font-size: 0.88rem;
        font-weight: 700 !important;
        line-height: 1.25;
        color: #1e293b !important;
    }

    #products-table td:nth-child(3) .product-identity { min-width: 0; flex: 1 1 auto; }
    #products-table td:nth-child(3) .product-name {
        display: -webkit-box;
        max-width: 100%;
        font-size: 0.82rem;
        font-weight: 400 !important;
        line-height: 1.3;
        color: #1e293b !important;
        white-space: normal !important;
        overflow-wrap: anywhere;
        word-break: break-word;
        overflow: hidden;
        -webkit-box-orient: vertical;
        -webkit-line-clamp: 2;
    }
    #products-table td:nth-child(3) .product-thumb-img,
    #products-table td:nth-child(3) .product-thumb-empty { width: 28px; height: 28px; flex: 0 0 28px; }
    #products-table td:nth-child(3) .product-variant {
        display: inline-block;
        width: fit-content;
        margin-top: 3px;
        padding: 1px 4px;
        border-radius: 5px;
        background: #eef4ff;
        color: #2456a6;
        font-size: .58rem;
        font-weight: 650;
    }
    #products-table td:nth-child(3) .product-sku {
        display: inline-block;
        max-width: 100%;
        width: fit-content;
        margin-top: 3px;
        padding: 1px 4px;
        border-radius: 5px;
        background: #f1f5f9;
        color: #475569;
        font-family: ui-monospace, SFMono-Regular, Menlo, monospace;
        font-size: .56rem;
        font-weight: 650;
        letter-spacing: .015em;
        white-space: normal;
        overflow-wrap: anywhere;
    }
    #products-table td:nth-child(3) .product-description {
        color: #64748b;
        font-size: .69rem;
        font-weight: 400;
        line-height: 1.3;
    }

    #products-table thead th,
    #products-table tbody td {
        text-align: left !important;
        font-weight: 400;
    }

    #products-table thead th {
        font-size: 0.7rem;
        font-weight: 600;
        letter-spacing: 0;
        color: #475569;
    }

    #products-table td:nth-child(6) small {
        white-space: normal !important;
        overflow-wrap: anywhere;
        line-height: 1.15;
    }

    #products-table td:nth-child(7) .badge {
        min-width: 40px;
        padding: 0.2rem 0.35rem;
        font-weight: 700;
    }

    #products-table .product-action-trigger {
        width: 30px;
        height: 30px;
        min-height: 30px;
        padding: 0;
        font-size: 0.9rem;
    }

    #products-table .product-action-trigger,
    #products-table .product-action-trigger:hover,
    #products-table .product-action-trigger:focus,
    #products-table .product-action-trigger:focus-visible,
    #products-table .product-action-trigger[aria-expanded="true"] {
        background: transparent !important;
        border-color: transparent !important;
        color: #475569 !important;
        -webkit-text-fill-color: #475569 !important;
        box-shadow: none !important;
    }

    #products-table .product-action-trigger:hover,
    #products-table .product-action-trigger:focus-visible,
    #products-table .product-action-trigger[aria-expanded="true"] {
        background: #f1f5f9 !important;
        border-color: #e2e8f0 !important;
        color: #1e293b !important;
        -webkit-text-fill-color: #1e293b !important;
    }

    #products-table .product-action-trigger:focus-visible {
        outline: 2px solid #93c5fd;
        outline-offset: 2px;
    }

    #products-table .product-action-trigger i {
        color: inherit !important;
        -webkit-text-fill-color: inherit !important;
    }

    @media (max-width: 991.98px) {
        #products-table {
            min-width: 840px !important;
        }
    }

    #products-table_wrapper .dataTables_paginate,
    #products-table_wrapper .dataTables_info {
        padding-top: 0.2rem;
        padding-bottom: 0;
        font-size: 0.78rem;
    }

    .inventory-table-card-body {
        padding: 0.4rem 0.45rem 0.25rem;
    }

    .import-guide-modal .modal-content {
        border: 0;
        border-radius: 18px;
        overflow: hidden;
        box-shadow: 0 28px 70px rgba(15, 23, 42, 0.24);
    }

    #transferStockModal .modal-dialog {
        max-height: calc(100vh - 2rem);
    }

    #transferStockModal .modal-content {
        display: flex;
        flex-direction: column;
        max-height: calc(100vh - 2rem);
    }

    #transferStockModal form {
        display: flex;
        flex: 1 1 auto;
        flex-direction: column;
        min-height: 0;
        overflow: hidden;
    }

    #transferStockModal .modal-header,
    #transferStockModal .modal-footer {
        flex: 0 0 auto;
    }

    #transferStockModal .modal-body {
        flex: 1 1 auto;
        min-height: 0;
        overflow-y: auto;
        overscroll-behavior: contain;
    }

    #transferStockModal .product-lookup-results {
        max-height: 15rem;
        overflow-y: auto;
        overscroll-behavior: contain;
    }

    .import-guide-hero {
        background: linear-gradient(135deg, #0f3a8a 0%, #2563eb 68%, #d7a928 100%);
        color: #fff;
        padding: 1.4rem 1.5rem;
    }

    .import-guide-hero h5 {
        color: #fff;
        font-size: 1.35rem;
        font-weight: 900;
    }

    .import-guide-hero p {
        color: rgba(255, 255, 255, 0.86);
        margin-bottom: 0;
    }

    .import-guide-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 1rem;
    }

    .import-guide-panel {
        border: 1px solid #e2e8f0;
        border-radius: 12px;
        padding: 1rem;
        background: #fff;
    }

    .import-guide-panel h6,
    .import-guide-examples h6 {
        color: #0f172a;
        font-weight: 900;
        margin-bottom: 0.75rem;
    }

    .import-guide-list {
        margin: 0;
        padding-left: 1.15rem;
        color: #475569;
        font-size: 0.88rem;
    }

    .import-guide-list li + li {
        margin-top: 0.4rem;
    }

    .import-guide-examples {
        border: 1px solid #bfdbfe;
        border-radius: 12px;
        padding: 1rem;
        background: #f8fbff;
    }

    .import-example-table {
        margin-bottom: 0;
        font-size: 0.82rem;
    }

    #products-table_wrapper .dataTables_paginate {
        text-align: center !important;
    }

    #products-table_wrapper .dataTables_paginate .pagination {
        display: inline-flex;
        width: auto;
        margin: 0.1rem auto 0 !important;
        gap: 0.25rem;
        justify-content: center;
        padding: 0.2rem;
        border: 1px solid #e5e7eb;
        border-radius: 12px;
        background: #fff;
        box-shadow: 0 8px 18px rgba(15, 23, 42, 0.06);
    }

    #products-table_wrapper .dataTables_paginate .page-link {
        min-height: 30px;
        padding: 0.28rem 0.62rem;
        border-radius: 8px;
    }

    .inventory-page-header,
    .inventory-page-header .card-body,
    .inventory-page-header .inventory-toolbar {
        overflow: visible;
    }

    .mobile-add-product-trigger {
        display: none;
    }
    
    @media print {
        .no-print, .dt-buttons, .main-header, .sidebar { display: none !important; }
    }

    @media (max-width: 767.98px) {
        .content.container-fluid {
            padding-left: 0.55rem;
            padding-right: 0.55rem;
        }

        .inventory-page-title {
            margin-bottom: 0.85rem;
        }

        .inventory-toolbar {
            grid-template-columns: repeat(2, minmax(0, 1fr));
            width: 100%;
            gap: 0.5rem;
        }

        .inventory-toolbar > * {
            min-width: 0;
        }

        .inventory-search-form {
            grid-column: 1 / -1;
            min-width: 0;
            width: 100%;
        }

        .inventory-toolbar-print,
        .inventory-toolbar-export,
        .inventory-toolbar-import,
        .inventory-toolbar-bulk-edit,
        .inventory-toolbar-add,
        .inventory-toolbar-clear,
        .inventory-toolbar-transfer,
        .inventory-toolbar-damages {
            grid-column: auto;
            grid-row: auto;
        }

        .inventory-toolbar .btn,
        .inventory-toolbar .dropdown,
        .inventory-toolbar .dropdown > .btn {
            width: 100%;
        }

        .inventory-toolbar .inventory-tool-btn {
            display: flex;
            align-items: center;
            justify-content: center;
            gap: 0.35rem;
            min-width: 0;
            min-height: 46px;
            height: auto;
            padding: 0.45rem 0.4rem;
            white-space: normal;
            text-align: center;
            line-height: 1.2;
            overflow-wrap: anywhere;
            word-break: normal;
        }

        .inventory-toolbar .inventory-tool-btn i {
            flex: 0 0 auto;
        }

        .inventory-toolbar .dropdown-toggle.inventory-tool-btn {
            padding-right: 0.4rem;
        }

        .inventory-toolbar .dropdown-menu {
            max-width: calc(100vw - 2rem);
            white-space: normal;
        }

        .inventory-toolbar-bulk-edit { grid-column: 1 / -1; }

        .inventory-table-shell {
            width: 100% !important;
            max-width: 100%;
            overflow-x: auto !important;
            overflow-y: visible !important;
            -webkit-overflow-scrolling: touch;
            overscroll-behavior-x: contain;
        }

        .inventory-table-card-body {
            padding-bottom: 5.5rem !important;
        }

        #products-table_wrapper {
            width: max-content !important;
            min-width: 100%;
        }

        #products-table {
            width: 840px !important;
            min-width: 840px !important;
            table-layout: fixed !important;
            font-size: 0.7rem;
        }

        #products-table thead th {
            padding: 0.35rem 0.2rem;
            white-space: nowrap;
            overflow-wrap: normal;
            word-break: normal;
            font-size: 0.58rem;
            text-align: center !important;
        }

        #products-table td {
            padding: 0.35rem 0.2rem;
            overflow-wrap: break-word;
            word-break: normal;
        }

        #products-table td:nth-child(3) > .d-flex {
            gap: 0.2rem;
        }

        #products-table td:nth-child(3) .product-thumb-img,
        #products-table td:nth-child(3) .product-thumb-empty {
            width: 24px;
            height: 24px;
            flex-basis: 24px;
            margin-right: 0.15rem !important;
        }

        #products-table td:nth-child(6) .text-nowrap {
            white-space: normal !important;
        }

        #products-table td:nth-child(6) small {
            display: block;
            line-height: 1.15;
            overflow-wrap: anywhere;
        }

        #products-table .product-action-trigger {
            width: 26px;
            height: 26px;
            min-height: 26px;
        }

        .desktop-add-product-trigger {
            display: none !important;
        }

        .mobile-add-product-trigger {
            position: fixed;
            right: 16px;
            bottom: 88px;
            z-index: 1040;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 0.45rem;
            padding: 0.9rem 1rem;
            border: 0;
            border-radius: 999px;
            background: linear-gradient(135deg, #198754 0%, #0f9d58 100%);
            color: #fff;
            box-shadow: 0 16px 36px rgba(15, 157, 88, 0.32);
            font-weight: 800;
        }

        .import-guide-grid {
            grid-template-columns: 1fr;
        }
    }
</style>

<div class="page-wrapper" id="main-content-wrapper">
    <div class="content container-fluid">

        <!-- Inline header and controls -->
        <div class="inventory-page-title no-print">
            <h4 class="mb-0 text-primary"><i class="fas fa-boxes me-2"></i>Inventory Management</h4>
        </div>
        <div class="card shadow-sm mb-3 no-print inventory-toolbar-card">
            <div class="card-body">
                <div class="inventory-toolbar">
                    <form method="GET" action="<?php echo e(route('product-list')); ?>" class="d-flex inventory-search-form inventory-toolbar-primary" id="inventory-toolbar-search-form">
                        <div class="input-group">
                            <input type="text" name="search" value="<?php echo e($search ?? ''); ?>" class="form-control" id="inventory-toolbar-search-input" placeholder="Search SKU or Name...">
                            <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i><span class="visually-hidden">Filter</span></button>
                        </div>
                    </form>

                    <?php if (!empty($search)) { ?>
                        <a href="<?php echo e(route('product-list')); ?>" class="btn btn-outline-secondary inventory-tool-btn inventory-toolbar-clear">
                            <i class="fas fa-filter-circle-xmark me-1"></i> Clear Filter
                        </a>
                    <?php } ?>

                    <button type="button" class="btn btn-outline-secondary inventory-tool-btn inventory-toolbar-print" id="inventory_print_btn">
                        <i class="fas fa-print me-1"></i> Print
                    </button>

                    <div class="dropdown inventory-toolbar-export">
                        <button class="btn btn-outline-primary dropdown-toggle inventory-tool-btn" type="button" data-bs-toggle="dropdown">
                            <i class="fas fa-upload me-1"></i> Stock Export
                        </button>
                        <ul class="dropdown-menu">
                            <li><a class="dropdown-item" href="<?php echo e(route('inventory.Products.export', ['format' => 'xls', 'search' => $search ?? null])); ?>"><i class="far fa-file-excel me-2 text-success"></i>Export Stock Excel</a></li>
                            <li><a class="dropdown-item" href="<?php echo e(route('inventory.Products.export', ['format' => 'csv', 'search' => $search ?? null])); ?>"><i class="fas fa-file-csv me-2 text-primary"></i>Export Stock CSV</a></li>
                            <li><a class="dropdown-item" href="#" id="export_pdf"><i class="far fa-file-pdf me-2 text-danger"></i>Export Stock PDF</a></li>
                        </ul>
                    </div>

                    <div class="dropdown inventory-toolbar-import">
                        <button class="btn btn-outline-success dropdown-toggle inventory-tool-btn" type="button" data-bs-toggle="dropdown">
                            <i class="fas fa-download me-1"></i> Bulk Stock Import
                        </button>
                        <ul class="dropdown-menu dropdown-menu-end">
                            <li><a class="dropdown-item" href="<?php echo e(route('inventory.Products.import.template')); ?>"><i class="far fa-file-lines me-2 text-primary"></i>Download Stock Template</a></li>
                            <li><button type="button" class="dropdown-item" data-bs-toggle="modal" data-bs-target="#importGuideModal"><i class="fas fa-file-upload me-2 text-success"></i>Upload Stock Spreadsheet</button></li>
                            @php($lastImportKey = 'product_import_last_' . (auth()->id() ?? 'guest'))
                            <?php if (\Illuminate\Support\Facades\Cache::has($lastImportKey)) { ?>
                                <li>
                                    <form action="<?php echo e(route('inventory.Products.import.undo')); ?>" method="POST" onsubmit="return confirm('Undo the last product import? This will delete the imported items and reset their stock.');">
                                        <?php echo csrf_field(); ?>
                                          <button type="submit" class="dropdown-item text-danger">
                                              <i class="fa-solid fa-rotate me-2"></i>Undo Last Import
                                          </button>
                                    </form>
                                </li>
                            <?php } ?>
                        </ul>
                    </div>

                    <?php if ($canBulkEditProducts) { ?>
                        <button type="button" class="btn btn-outline-primary inventory-tool-btn inventory-toolbar-bulk-edit" data-bs-toggle="modal" data-bs-target="#bulkEditProductsModal" data-bulk-edit-scope="selected">
                            <i class="fas fa-pen-to-square me-1"></i> Bulk Edit Inventory
                        </button>
                    <?php } ?>

                    <a href="<?php echo e(route('add-products')); ?>" class="btn btn-success desktop-add-product-trigger inventory-tool-btn inventory-toolbar-add">
                        <i class="fa fa-plus"></i> Add Product
                    </a>
                    <a href="{{ route('inventory.Products', ['adjust' => 1]) }}" class="btn btn-primary inventory-tool-btn">
                        <i class="fas fa-sliders me-1"></i> Stock Adjustment
                    </a>
                    <?php if (\Illuminate\Support\Facades\Route::has('inventory.damages')) { ?>
                        <a href="<?php echo e(route('inventory.damages')); ?>" class="btn btn-outline-danger inventory-tool-btn inventory-toolbar-damages">
                            <i class="fas fa-triangle-exclamation"></i> Damage &amp; Stock Status
                        </a>
                    <?php } ?>
                    <?php if ($showStockTransferModal) { ?>
                        <button type="button" class="btn btn-outline-dark inventory-tool-btn inventory-toolbar-transfer" data-bs-toggle="modal" data-bs-target="#transferStockModal">
                            <i class="fas fa-right-left"></i> Quick transfer
                        </button>
                        <a href="<?php echo e(route('inventory.transfer.create')); ?>" class="btn btn-primary inventory-tool-btn">
                            <i class="fas fa-file-circle-plus"></i> New transfer document
                        </a>
                    <?php } ?>
                </div>
            </div>
        </div>

        <div class="card shadow-sm">
            <div class="card-body inventory-table-card-body">
                <form id="bulk-delete-products-form" method="POST" action="<?php echo e(route('inventory.Products.bulk-destroy')); ?>" class="inventory-bulk-bar no-print">
                    <?php echo csrf_field(); ?>
                    <?php echo method_field('DELETE'); ?>
                    <strong><span id="bulk-selected-count">0</span> selected</strong>
                    <span class="text-muted">Edit or remove selected stock items.</span>
                    <button type="button" class="btn btn-outline-secondary btn-sm" id="bulk-clear-selection">Clear selection</button>
                    <?php if ($canBulkEditProducts) { ?>
                        <button type="button" class="btn btn-outline-primary btn-sm" data-bs-toggle="modal" data-bs-target="#bulkEditProductsModal" data-bulk-edit-scope="selected">
                            <i class="fas fa-pen-to-square me-1"></i> Edit Selected
                        </button>
                    <?php } ?>
                    <button type="submit" class="btn btn-danger btn-sm ms-auto">
                        <i class="far fa-trash-alt me-1"></i> Delete Selected
                    </button>
                </form>
                <div class="inventory-table-shell">
                    <table class="table table-hover table-striped" id="products-table">
                        <thead class="thead-light">
                            <tr>
                                <th class="inventory-select-cell no-print">
                                    <input type="checkbox" class="form-check-input" id="select-all-products" aria-label="Select all visible stock items">
                                </th>
                                <th>#</th>
                                <th>Item / SKU</th>
                                <th>Category</th>
                                <th>Base Unit</th>
                                <th>Packaging</th>
                                <th>Stock</th>
                                <th>S. Price</th>
                                <th>P. Price</th>
                                <th class="text-center no-print">Action</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($hasProductRows) {
                                $productIndex = method_exists($products, 'firstItem') ? ($products->firstItem() ?? 1) : 1;
                                foreach ($productRowsForView as $product) {
                            ?>
                                    <tr>
                                        <td class="inventory-select-cell no-print">
                                            <input type="checkbox" class="form-check-input product-select-checkbox" value="<?php echo e($product->id); ?>" aria-label="Select <?php echo e($product->name); ?>">
                                        </td>
                                        <td><?php echo e($productIndex); ?></td>
                                        <td>
                                            <div class="d-flex align-items-center product-identity-wrap">
                                                <?php if (!empty($product->image_url)) { ?>
                                                    <img src="<?php echo e($product->image_url); ?>" class="rounded me-2 product-thumb-img" alt="<?php echo e($product->name); ?>" loading="lazy" onerror="this.classList.add('d-none'); if (this.nextElementSibling) this.nextElementSibling.classList.remove('d-none');">
                                                    <span class="product-thumb-empty d-none"><i class="fas fa-box-open"></i></span>
                                                <?php } else { ?>
                                                    <span class="product-thumb-empty"><i class="fas fa-box-open"></i></span>
                                                <?php } ?>
                                                <div class="product-identity">
                                                    <div class="fw-semibold text-dark product-name"><?php echo e($product->name); ?></div>
                                                    <?php if ($product->variantLabel() !== '') { ?><span class="product-variant"><?php echo e($product->variantLabel()); ?></span><?php } ?>
                                                    <span class="product-sku">SKU: <?php echo e($product->sku); ?></span>
                                                    <?php if (filled($product->description)) { ?><small class="product-description"><?php echo e(\Illuminate\Support\Str::limit(strip_tags((string) $product->description), 76)); ?></small><?php } ?>
                                                </div>
                                            </div>
                                        </td>
                                        <td><?php echo e($product->category_name ?? 'N/A'); ?></td>
                                        <td><span class="badge bg-soft-info text-info"><?php echo e($product->base_unit_name); ?></span></td>
                                        <td>
                                                <?php
                                                    $piecesPerCarton = max((int) ($product->units_per_carton ?? 0), 0);
                                                    $piecesPerRoll = max((int) ($product->units_per_roll ?? 0), 0);
                                                    $rollsPerCarton = $piecesPerRoll > 0 && $piecesPerCarton > 0 ? (int) floor($piecesPerCarton / $piecesPerRoll) : 0;
                                                ?>
                                                <?php if ((int) ($product->units_per_roll ?? 0) > 0) { ?>
                                                    <small class="d-block text-nowrap">Pieces / Carton: <strong><?php echo e($piecesPerCarton); ?></strong></small>
                                                    <small class="d-block text-nowrap">Pieces / Roll: <strong><?php echo e($piecesPerRoll); ?></strong></small>
                                                    <small class="d-block text-nowrap">Rolls / Carton: <strong><?php echo e($rollsPerCarton); ?></strong></small>
                                                <?php } else { ?>
                                                    <small class="d-block text-nowrap">Pieces / Carton: <strong><?php echo e($piecesPerCarton); ?></strong></small>
                                                    <small class="d-block text-nowrap">Roll Layer: <strong>Not used</strong></small>
                                                <?php } ?>
                                        </td>
                                        <td>
                                            <?php
                                                $displayStock = (float) ($product->active_branch_stock ?? $product->stock);
                                                $hasActiveBranch = !empty($activeBranch['name'] ?? null);
                                            ?>
                                            <span class="badge <?php echo e($displayStock <= 5 ? 'bg-danger' : 'bg-success'); ?>">
                                                <?php echo e(\App\Support\CompactNumber::format((float) $displayStock, 2)); ?>
                                            </span>
                                            <?php if ($hasActiveBranch) { ?>
                                                <div class="small text-muted mt-1"><?php echo e($activeBranch['name']); ?></div>
                                            <?php } ?>
                                        </td>
                                        <td>
                                            <div><?php echo e(\App\Support\CompactNumber::format((float) $product->price, 2)); ?></div>
                                            <?php if (!is_null($product->wholesale_price) || !is_null($product->special_price)) { ?>
                                                <small class="d-block text-muted">Wholesale: <?php echo e(!is_null($product->wholesale_price) ? \App\Support\CompactNumber::format((float) $product->wholesale_price, 2) : '-'); ?></small>
                                                <small class="d-block text-muted">Special: <?php echo e(!is_null($product->special_price) ? \App\Support\CompactNumber::format((float) $product->special_price, 2) : '-'); ?></small>
                                            <?php } ?>
                                        </td>
                                        <td><?php echo e(\App\Support\CompactNumber::format((float) $product->purchase_price, 2)); ?></td>
                                        <td class="text-center no-print">
                                            <div class="dropdown">
                                                <button type="button" class="btn product-action-trigger" data-bs-toggle="dropdown" aria-label="Manage <?php echo e($product->name); ?>" title="Manage product" aria-expanded="false">
                                                    <i class="fas fa-ellipsis-v" aria-hidden="true"></i>
                                                    <span class="visually-hidden">Manage</span>
                                                </button>
                                                <div class="dropdown-menu dropdown-menu-end product-action-menu">
                                                    <a class="dropdown-item" href="<?php echo e(route('inventory.history', $product->id)); ?>"><i class="fas fa-chart-line me-2"></i>Run Report</a>
                                                    <a class="dropdown-item" href="<?php echo e(route('inventory.Products.edit', $product->id)); ?>"><i class="far fa-edit me-2"></i>Edit</a>
                                                    <a class="dropdown-item" href="{{ route('inventory.Products', ['adjust' => 1, 'product_id' => $product->id, 'branch_id' => $activeBranch['id'] ?? null]) }}"><i class="fas fa-sliders me-2"></i>Adjust stock</a>
                                                    <?php if (\Illuminate\Support\Facades\Route::has('inventory.damage.store')) { ?>
                                                        <button type="button" class="dropdown-item text-warning product-damage-btn"
                                                            data-product-id="<?php echo e($product->id); ?>"
                                                            data-product-name="<?php echo e($product->name); ?>"
                                                            data-available-stock="<?php echo e($displayStock); ?>"
                                                            data-bs-toggle="modal"
                                                            data-bs-target="#recordDamageModal">
                                                            <i class="fas fa-triangle-exclamation me-2"></i>Record Damage
                                                        </button>
                                                    <?php } ?>
                                                    <?php if ($showBranchRemoveAction) { ?>
                                                        <?php if ($displayStock <= 0) { ?>
                                                            <form action="<?php echo e(route('inventory.branch-products.remove', $product->id)); ?>" method="POST" onsubmit="return confirm('Remove this product from <?php echo e($activeBranch['name']); ?>?');">
                                                                <?php echo csrf_field(); ?><?php echo method_field('DELETE'); ?>
                                                                <button type="submit" class="dropdown-item text-warning"><i class="fas fa-right-from-bracket me-2"></i>Remove from this branch</button>
                                                            </form>
                                                        <?php } else { ?>
                                                            <span class="dropdown-item text-muted" title="Transfer remaining stock out first"><i class="fas fa-lock me-2"></i>Transfer stock out to remove</span>
                                                        <?php } ?>
                                                    <?php } ?>
                                                    <form action="<?php echo e(route('inventory.Products.destroy', $product->id)); ?>" method="POST" onsubmit="return confirm('Permanently delete this company product from all branches?');">
                                                        <?php echo csrf_field(); ?><?php echo method_field('DELETE'); ?>
                                                        <button type="submit" class="dropdown-item text-danger"><i class="far fa-trash-alt me-2"></i>Delete company product</button>
                                                    </form>
                                                </div>
                                            </div>
                                        </td>
                                    </tr>
                            <?php
                                    $productIndex++;
                                }
                            } else {
                            ?>
                                <tr>
                                    <td colspan="10" class="text-center text-muted py-4">No products found.</td>
                                </tr>
                            <?php } ?>
                        </tbody>
                    </table>
                </div>
                <?php if ($products instanceof \Illuminate\Pagination\AbstractPaginator) { ?>
                    <?php echo $products->links(); ?>
                <?php } ?>
            </div>
        </div>
    </div>
</div>

<a href="<?php echo e(route('add-products')); ?>" class="mobile-add-product-trigger no-print" aria-label="Add product">
    <i class="fas fa-plus"></i>
    <span>Add Product</span>
</a>

<?php if ($canBulkEditProducts) { ?>
<div class="modal fade" id="bulkEditProductsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form id="bulk-edit-products-form" method="POST" action="<?php echo e(route('inventory.Products.bulk-update')); ?>">
                <?php echo csrf_field(); ?>
                <input type="hidden" name="search" value="<?php echo e($search ?? ''); ?>">
                <div class="modal-header">
                    <div>
                        <h5 class="modal-title">Bulk edit inventory</h5>
                        <small class="text-muted">Catalog details only. On-hand stock remains unchanged.</small>
                    </div>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <div class="form-label fw-semibold">Items to update</div>
                        <div class="d-flex flex-column gap-2">
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="target_scope" value="selected" id="bulk-edit-scope-selected" disabled>
                                <span class="form-check-label">Selected items (<span id="bulk-edit-selected-count">0</span>)</span>
                            </label>
                            <label class="form-check">
                                <input class="form-check-input" type="radio" name="target_scope" value="all" id="bulk-edit-scope-all" checked>
                                <span class="form-check-label">All inventory items<?php if (filled($search ?? '')) { ?> matching “<?php echo e($search); ?>”<?php } ?> in this business</span>
                            </label>
                        </div>
                    </div>
                    <div class="alert alert-info py-2">Leave a field blank to keep its current value. Purchase unit settings apply to every chosen item; the conversion rate is stock units inside one purchase unit. On-hand stock will not change.</div>
                    <div class="row g-3">
                        <div class="col-md-6"><label class="form-label" for="bulk-edit-price">Selling price</label><input class="form-control" id="bulk-edit-price" name="price" type="number" min="0" step="0.01" placeholder="No change"></div>
                        <div class="col-md-6"><label class="form-label" for="bulk-edit-purchase-price">Purchase price</label><input class="form-control" id="bulk-edit-purchase-price" name="purchase_price" type="number" min="0" step="0.01" placeholder="No change"></div>
                        <div class="col-md-6"><label class="form-label" for="bulk-edit-wholesale-price">Wholesale price</label><input class="form-control" id="bulk-edit-wholesale-price" name="wholesale_price" type="number" min="0" step="0.01" placeholder="No change"></div>
                        <div class="col-md-6"><label class="form-label" for="bulk-edit-special-price">Special price</label><input class="form-control" id="bulk-edit-special-price" name="special_price" type="number" min="0" step="0.01" placeholder="No change"></div>
                        <div class="col-md-6"><label class="form-label" for="bulk-edit-category">Category</label><select class="form-select" id="bulk-edit-category" name="category_id"><option value="">No change</option><?php foreach ($categories as $category) { ?><option value="<?php echo e($category->id); ?>"><?php echo e($category->name); ?></option><?php } ?></select></div>
                        <div class="col-md-6">
                            <label class="form-label" for="bulk-edit-purchase-unit">Purchase unit</label>
                            <select class="form-select" id="bulk-edit-purchase-unit" name="purchase_unit_id">
                                <option value="">No change</option>
                                <?php foreach (($units ?? collect()) as $unit) { ?>
                                    <option value="<?php echo e($unit->id); ?>"><?php echo e($unit->name); ?> (<?php echo e($unit->symbol); ?>)</option>
                                <?php } ?>
                            </select>
                            <small class="form-text text-muted">The unit the business buys this product in.</small>
                        </div>
                        <div class="col-md-6">
                            <label class="form-label" for="bulk-edit-conversion-rate">Stock units per purchase unit</label>
                            <input class="form-control" id="bulk-edit-conversion-rate" name="conversion_rate" type="number" min="0.000001" step="0.000001" placeholder="No change">
                            <small class="form-text text-muted">Required when setting a purchase unit. Use separate bulk edits for products with different pack sizes.</small>
                        </div>
                        <div class="col-md-6"><label class="form-label" for="bulk-edit-status">Status</label><select class="form-select" id="bulk-edit-status" name="status"><option value="">No change</option><option value="active">Active</option><option value="inactive">Inactive</option></select></div>
                        <div class="col-md-6"><label class="form-label" for="bulk-edit-reorder-level">Reorder level</label><input class="form-control" id="bulk-edit-reorder-level" name="reorder_level" type="number" min="0" step="1" placeholder="No change"></div>
                    </div>
                    <div class="small text-danger mt-3" id="bulk-edit-confirmation-note" hidden>All matching items will be updated. Review the selected fields before continuing.</div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-light" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary"><i class="fas fa-check me-1"></i> Apply changes</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php } ?>

<?php if ($showStockTransferModal) { ?>
<div class="modal fade" id="transferStockModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="<?php echo e(route('inventory.transfer')); ?>">
                <?php echo csrf_field(); ?>
                <div class="modal-header">
                    <h5 class="modal-title">Transfer Stock Between Branches</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <?php $transferErrors = isset($errors) ? $errors : session('errors'); ?>
                    <p class="text-muted mb-3">Add a product to another branch without re-entering it, or move stock from the selected source branch.</p>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="add_all_products" id="transfer-all-products" value="1" <?php if (old('add_all_products')) { ?>checked<?php } ?>>
                        <label class="form-check-label fw-semibold" for="transfer-all-products">Add all company products to the destination with zero stock</label>
                        <div class="form-text">Existing destination stock is left unchanged. This adds catalog availability only.</div>
                    </div>
                    <div class="form-check mb-3">
                        <input class="form-check-input" type="checkbox" name="transfer_all_stock" id="transfer-all-stock" value="1" <?php if (old('transfer_all_stock')) { ?>checked<?php } ?>>
                        <label class="form-check-label fw-semibold" for="transfer-all-stock">Transfer all available stock for all company products</label>
                        <div class="form-text">Moves each product's full available quantity from the source branch. The business-wide total stays the same.</div>
                    </div>
                    <?php if ($transferErrors && $transferErrors->has('add_all_products')) { ?>
                        <div class="invalid-feedback d-block mb-3"><?php echo e($transferErrors->first('add_all_products')); ?></div>
                    <?php } ?>
                    <div class="mb-3">
                        <label class="form-label">Product</label>
                        <div class="product-lookup" data-search-url="<?php echo e($transferProductsSearchUrl); ?>">
                            <input type="search" name="product_search" value="<?php echo e(old('product_search')); ?>" class="form-control product-lookup-input" placeholder="Click to browse products or type a name / SKU" autocomplete="off" aria-autocomplete="list">
                            <input type="hidden" name="product_id" class="product-lookup-id" value="<?php echo e(old('product_id')); ?>">
                            <div class="list-group product-lookup-results mt-1" role="listbox"></div>
                            <small class="text-muted product-lookup-selected"><?php if (old('product_id')) { ?>Selected: <?php echo e(old('product_search')); ?><?php } ?></small>
                            <?php if ($transferErrors && $transferErrors->has('product_id')) { ?>
                                <div class="invalid-feedback d-block"><?php echo e($transferErrors->first('product_id')); ?></div>
                            <?php } ?>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">From Branch</label>
                            <select name="from_branch_id" class="form-select" required>
                                <option value="">Select source</option>
                                <?php foreach ($branchOptionsForView as $branch) { ?>
                                    <option value="<?php echo e($branch['id']); ?>" <?php if ($transferSourceBranchId === (string) $branch['id']) { ?>selected<?php } ?>><?php echo e($branch['name']); ?></option>
                                <?php } ?>
                            </select>
                            <?php if ($transferErrors && $transferErrors->has('from_branch_id')) { ?>
                                <div class="invalid-feedback d-block"><?php echo e($transferErrors->first('from_branch_id')); ?></div>
                            <?php } ?>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">To Branch</label>
                            <select name="to_branch_id" class="form-select" required>
                                <option value="">Select destination</option>
                                <?php foreach ($branchOptionsForView as $branch) { ?>
                                    <option value="<?php echo e($branch['id']); ?>" <?php if ($transferDestinationBranchId === (string) $branch['id']) { ?>selected<?php } ?> <?php if ($transferSourceBranchId === (string) $branch['id']) { ?>disabled<?php } ?>><?php echo e($branch['name']); ?></option>
                                <?php } ?>
                            </select>
                            <?php if ($transferErrors && $transferErrors->has('to_branch_id')) { ?>
                                <div class="invalid-feedback d-block"><?php echo e($transferErrors->first('to_branch_id')); ?></div>
                            <?php } ?>
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Quantity</label>
                        <input type="number" step="0.01" min="0" name="quantity" value="<?php echo e(old('quantity')); ?>" class="form-control">
                        <div class="form-text">Enter 0 to add this product to the destination catalog without moving stock.</div>
                        <?php if ($transferErrors && $transferErrors->has('quantity')) { ?>
                            <div class="invalid-feedback d-block"><?php echo e($transferErrors->first('quantity')); ?></div>
                        <?php } ?>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary" id="transfer-stock-submit">Transfer / Add Product</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php } ?>

<?php if (\Illuminate\Support\Facades\Route::has('inventory.damage.store')) { ?>
<div class="modal fade" id="recordDamageModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <form method="POST" action="<?php echo e(route('inventory.damage.store')); ?>">
                <?php echo csrf_field(); ?>
                <div class="modal-header">
                    <h5 class="modal-title">Record Damaged Stock</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <div class="mb-3">
                        <label class="form-label">Product</label>
                        <div class="product-lookup" data-search-url="<?php echo e($transferProductsSearchUrl); ?>">
                            <input type="search" class="form-control product-lookup-input" placeholder="Type at least 2 characters to search" autocomplete="off">
                            <input type="hidden" name="product_id" class="product-lookup-id" id="damage-product-select" required>
                            <div class="list-group product-lookup-results mt-1" role="listbox"></div>
                            <small class="text-muted product-lookup-selected"></small>
                        </div>
                    </div>
                    <div class="row">
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Damaged Quantity</label>
                            <input type="number" step="0.01" min="0.01" name="quantity" class="form-control" required>
                        </div>
                        <div class="col-md-6 mb-3">
                            <label class="form-label">Reason</label>
                            <select name="reason" class="form-select" required>
                                <option value="Expired">Expired</option>
                                <option value="Spoiled">Spoiled</option>
                                <option value="Broken">Broken</option>
                                <option value="Leaking">Leaking</option>
                                <option value="Contaminated">Contaminated</option>
                                <option value="Other">Other</option>
                            </select>
                        </div>
                    </div>
                    <div class="mb-0">
                        <label class="form-label">Notes</label>
                        <textarea name="remarks" class="form-control" rows="3" placeholder="Batch, expiry date, staff note, or disposal detail"></textarea>
                    </div>
                    <div class="small text-muted mt-2" id="damage-stock-note"></div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-danger">Record Damage</button>
                </div>
            </form>
        </div>
    </div>
</div>
<?php } ?>

<div class="modal fade import-guide-modal" id="importGuideModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered">
        <div class="modal-content">
            <div class="import-guide-hero">
                <div class="d-flex align-items-start justify-content-between gap-3">
                    <div>
                        <h5 class="modal-title mb-2">Before You Import</h5>
                        <p>SmartProbook can create or update products from CSV, XLS, or XLSX files. Only the product name is required.</p>
                    </div>
                    <button type="button" class="btn-close btn-close-white" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
            </div>
            <div class="modal-body p-4">
                <div class="import-guide-grid mb-3">
                    <div class="import-guide-panel">
                        <h6><i class="fas fa-circle-check text-success me-2"></i>Required Column</h6>
                        <ul class="import-guide-list">
                            <li><strong>Product Name</strong> - enter one product per row.</li>
                        </ul>
                    </div>
                    <div class="import-guide-panel">
                        <h6><i class="fas fa-sliders text-primary me-2"></i>Optional Columns</h6>
                        <ul class="import-guide-list">
                            <li><strong>Stock Unit</strong> is how the app counts and prices the product: choose pcs for individual pieces, kg for kilograms, or roll or carton if you count only whole rolls or cartons.</li>
                            <li><strong>Packaging / measurements</strong> describes what fits inside one carton or roll; it is not the quantity in stock.</li>
                            <li><strong>Opening stock quantity</strong> is the number of cartons, extra rolls and extra pieces you currently have in the selected branch.</li>
                            <li>Enter the number of cartons. For cartons containing rolls, enter rolls per carton and pieces per roll.</li>
                            <li>Enter any extra rolls and individual pieces outside the cartons. For kg, litres or other units, enter the extra amount in Extra Pieces / Stock Units.</li>
                            <li>If the stock unit is roll, enter Rolls per Carton and Extra Rolls; leave Pcs / Units per Roll blank.</li>
                            <li>For cartons without rolls, use Units per Carton (no rolls) instead of the roll columns.</li>
                            <li>Prices are per Stock Unit; carton prices are calculated from the carton size. SKU and barcode are optional.</li>
                        </ul>
                    </div>
                </div>
                <div class="import-guide-examples">
                    <h6><i class="far fa-lightbulb text-warning me-2"></i>Examples</h6>
                    <div class="table-responsive">
                        <table class="table table-sm import-example-table">
                            <thead>
                                <tr>
                                    <th scope="colgroup">Product</th>
                                    <th scope="colgroup" colspan="4">Packaging / measurements</th>
                                    <th scope="colgroup" colspan="3">Opening stock quantity</th>
                                    <th scope="colgroup">Total</th>
                                </tr>
                                <tr>
                                    <th>Product Name</th>
                                    <th>Stock Unit</th>
                                    <th>Rolls per Carton</th>
                                    <th>Pcs / Units per Roll</th>
                                    <th>Units per Carton (no rolls)</th>
                                    <th>Number of Cartons</th>
                                    <th>Extra Rolls</th>
                                    <th>Extra Pieces / Stock Units</th>
                                    <th>Total stock</th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr>
                                    <td>Sachets</td>
                                    <td>pcs</td>
                                    <td>10</td>
                                    <td>12</td>
                                    <td>—</td>
                                    <td>2</td>
                                    <td>3</td>
                                    <td>4</td>
                                    <td>280 pcs</td>
                                </tr>
                                <tr>
                                    <td>Noodles</td>
                                    <td>pcs</td>
                                    <td>—</td>
                                    <td>—</td>
                                    <td>40</td>
                                    <td>10</td>
                                    <td>—</td>
                                    <td>5</td>
                                    <td>405 pcs</td>
                                </tr>
                                <tr>
                                    <td>Rice</td>
                                    <td>kg</td>
                                    <td>—</td>
                                    <td>—</td>
                                    <td>25</td>
                                    <td>2</td>
                                    <td>—</td>
                                    <td>1.5</td>
                                    <td>51.5 kg</td>
                                </tr>
                                <tr>
                                    <td>Sealed boxes</td>
                                    <td>carton</td>
                                    <td>—</td>
                                    <td>—</td>
                                    <td>—</td>
                                    <td>10</td>
                                    <td>—</td>
                                    <td>—</td>
                                    <td>10 cartons</td>
                                </tr>
                            </tbody>
                        </table>
                    </div>
                    <p class="small text-muted mb-0 mt-2">For stock counted only in cartons, choose carton and enter the Number of Cartons. The workbook includes more instructions; old templates are still supported.</p>
                </div>
            </div>
            <div class="modal-footer">
                <a href="<?php echo e(route('inventory.Products.import.template')); ?>" class="btn btn-light border">
                    <i class="far fa-file-lines me-2"></i>Template
                </a>
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal" data-bs-toggle="modal" data-bs-target="#importProductsModal">
                    OK / Continue
                </button>
            </div>
        </div>
    </div>
</div>

<div class="modal fade" id="importProductsModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable">
        <div class="modal-content">
            <form method="POST" action="<?php echo e(route('inventory.Products.import')); ?>" enctype="multipart/form-data">
                <?php echo csrf_field(); ?>
                <div class="modal-header">
                    <h5 class="modal-title">Bulk Stock Import</h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body" tabindex="0">
                    <p class="text-muted mb-3">Use the stock spreadsheet template to import many products, prices, packaging, and opening stock quantities at once. Missing SKU values will be generated automatically.</p>
                    <div class="alert alert-info small mb-3">
                        <strong>Simple steps:</strong>
                        <ul class="mb-0 ps-3">
                            <li>Download the Excel template and enter one product per row.</li>
                            <li>Choose how the product is counted: pcs for individual pieces, kg for kilograms, or roll or carton for whole rolls or cartons. You can also enter c for carton.</li>
                            <li>In Packaging / measurements, describe what is inside one carton or roll. In Opening stock quantity, enter the cartons and extra rolls or pieces you have.</li>
                            <li>Prices are for one stock unit: for pcs, enter the price of one piece, not one carton. Product Name is required.</li>
                            <li>The workbook creates new products and opening stock in the selected branch, using the same packaging conversions as the product form.</li>
                            <li>Leave SKU blank to generate one automatically.</li>
                            <li>The new template creates products and skips duplicates. Older CSV or Excel files are still accepted.</li>
                        </ul>
                    </div>
                    <div class="mb-3">
                        <a href="<?php echo e(route('inventory.Products.import.template')); ?>" class="btn btn-light border w-100">
                            <i class="far fa-file-excel me-2"></i>Download Simple Excel Template
                        </a>
                    </div>
                    <div>
                        <label class="form-label">Spreadsheet File</label>
                        <input type="file" name="import_file" class="form-control" accept=".csv,.txt,.xls,.xlsx,text/csv,application/vnd.ms-excel,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet" required>
                    </div>
                    <div class="mt-3">
                        <label class="form-label d-flex align-items-center gap-2">
                            <input type="checkbox" name="update_existing" value="1">
                            <span>Update existing products when duplicates are found</span>
                        </label>
                        <small class="text-muted">For older spreadsheets only. The simple template cannot update existing products.</small>
                    </div>
                    <div>
                        <label class="form-label">Apply Opening Stock To Branch</label>
                        <select name="branch_id" class="form-select">
                            <option value="">Use Active Branch</option>
                            <?php foreach ($branchOptionsForView as $branch) { ?>
                                <option value="<?php echo e($branch['id']); ?>"><?php echo e($branch['name']); ?></option>
                            <?php } ?>
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                    <button type="submit" class="btn btn-primary">Import Stock Spreadsheet</button>
                </div>
            </form>
        </div>
    </div>
</div>

@push('scripts')
<!-- Required DataTables Buttons Assets -->
<script src="https://cdnjs.cloudflare.com/ajax/libs/jszip/3.10.1/jszip.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/pdfmake.min.js"></script>
<script src="https://cdnjs.cloudflare.com/ajax/libs/pdfmake/0.1.53/vfs_fonts.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/dataTables.buttons.min.js"></script>
<script src="https://cdn.datatables.net/buttons/2.4.2/js/buttons.html5.min.js"></script>

<script>
    $(document).ready(function() {
        var selectionStorageKey = <?php echo json_encode('inventory-product-selection:v2:' . (auth()->id() ?? 'guest') . ':' . (session('current_tenant_id') ?? auth()->user()?->company_id ?? '') . ':' . ($activeBranch['id'] ?? $activeBranch['scope'] ?? 'all')); ?>;
        var selectedProductIds = new Set();
        try {
            var storedProductIds = JSON.parse(window.sessionStorage.getItem(selectionStorageKey) || '[]');
            if (Array.isArray(storedProductIds)) {
                storedProductIds.forEach(function(id) {
                    if (/^[1-9]\d*$/.test(String(id))) selectedProductIds.add(String(id));
                });
            }
        } catch (storageError) {}
        var deletedProductIds = <?php echo json_encode(array_map('strval', session('inventory_deleted_product_ids', []))); ?>;
        deletedProductIds.forEach(function(id) { selectedProductIds.delete(id); });
        var bulkForm = $('#bulk-delete-products-form');
        var bulkEditForm = $('#bulk-edit-products-form');
        var bulkCount = $('#bulk-selected-count');
        var selectAllProducts = $('#select-all-products');
        var toolbarSearchInput = $('#inventory-toolbar-search-input');

        function syncBulkDeleteForm() {
            bulkForm.find('input[name="product_ids[]"]').remove();
            bulkEditForm.find('input[name="product_ids[]"]').remove();
            selectedProductIds.forEach(function(id) {
                var hiddenId = $('<input>', {
                    type: 'hidden',
                    name: 'product_ids[]',
                    value: id
                });
                hiddenId.clone().appendTo(bulkForm);
                hiddenId.appendTo(bulkEditForm);
            });

            bulkCount.text(selectedProductIds.size);
            bulkForm.toggleClass('is-visible', selectedProductIds.size > 0);
            $('#bulk-edit-selected-count').text(selectedProductIds.size);
            $('#bulk-edit-scope-selected').prop('disabled', selectedProductIds.size === 0);
            try {
                window.sessionStorage.setItem(selectionStorageKey, JSON.stringify(Array.from(selectedProductIds)));
            } catch (storageError) {}
        }

        var bulkEditModal = document.getElementById('bulkEditProductsModal');
        if (bulkEditModal) {
            bulkEditModal.addEventListener('show.bs.modal', function(event) {
                var selectedScope = event.relatedTarget && event.relatedTarget.getAttribute('data-bulk-edit-scope') === 'selected';
                var selectedRadio = document.getElementById('bulk-edit-scope-selected');
                var allRadio = document.getElementById('bulk-edit-scope-all');
                selectedRadio.checked = selectedScope && selectedProductIds.size > 0;
                allRadio.checked = !selectedRadio.checked;
            });
            bulkEditModal.addEventListener('change', function(event) {
                if (event.target && event.target.name === 'target_scope') {
                    document.getElementById('bulk-edit-confirmation-note').hidden = event.target.value !== 'all';
                }
            });
        }
        if (bulkEditForm.length) {
            bulkEditForm.on('submit', function(event) {
                var scope = bulkEditForm.find('[name="target_scope"]:checked').val();
                if (scope === 'selected' && selectedProductIds.size === 0) {
                    event.preventDefault();
                    window.alert('Select at least one inventory item first.');
                    return;
                }
                var hasChanges = bulkEditForm.find('input[name], select[name]')
                    .filter('[name="price"], [name="purchase_price"], [name="wholesale_price"], [name="special_price"], [name="category_id"], [name="purchase_unit_id"], [name="conversion_rate"], [name="status"], [name="reorder_level"]')
                    .filter(function() { return String($(this).val() || '') !== ''; }).length > 0;
                if (!hasChanges) {
                    event.preventDefault();
                    window.alert('Enter or select at least one value to apply.');
                    return;
                }
                if (scope === 'all' && !window.confirm('Apply these changes to all matching inventory items in this business?')) {
                    event.preventDefault();
                }
            });
        }

        function currentPageProductChecks() {
            if (typeof table !== 'undefined' && table) {
                return $(table.rows({ page: 'current', search: 'applied' }).nodes()).find('.product-select-checkbox');
            }

            return $('.product-select-checkbox');
        }

        function syncVisibleProductChecks() {
            $('.product-select-checkbox').each(function() {
                this.checked = selectedProductIds.has(String(this.value));
            });

            var pageChecks = currentPageProductChecks();
            var checkedOnPage = pageChecks.filter(':checked').length;
            selectAllProducts.prop('checked', pageChecks.length > 0 && checkedOnPage === pageChecks.length);
            selectAllProducts.prop('indeterminate', checkedOnPage > 0 && checkedOnPage < pageChecks.length);
        }

        function htmlEscape(value) {
            return String(value == null ? '' : value).replace(/[&<>"']/g, function(match) {
                return {
                    '&': '&amp;',
                    '<': '&lt;',
                    '>': '&gt;',
                    '"': '&quot;',
                    "'": '&#039;'
                }[match];
            });
        }

        function printableCellText(cell) {
            return $(cell)
                .clone()
                .find('img, button, .dropdown, input, .product-thumb-empty')
                .remove()
                .end()
                .text()
                .replace(/\s+/g, ' ')
                .trim();
        }

        function printInventoryTable() {
            var printableColumns = [];
            $('#products-table thead th').each(function(index) {
                if (!$(this).hasClass('no-print')) {
                    printableColumns.push({
                        index: index,
                        label: $(this).text().replace(/\s+/g, ' ').trim()
                    });
                }
            });

            var rows = table.rows({ search: 'applied', page: 'all' }).nodes().toArray();
            var bodyRows = rows.map(function(row) {
                var cells = $(row).children('td');
                var cellHtml = printableColumns.map(function(column) {
                    return '<td>' + htmlEscape(printableCellText(cells[column.index])) + '</td>';
                }).join('');

                return '<tr>' + cellHtml + '</tr>';
            }).join('');

            var printedAt = new Date().toLocaleString();
            var headerHtml = printableColumns.map(function(column) {
                return '<th>' + htmlEscape(column.label) + '</th>';
            }).join('');
            var columnWidths = ['5%', '25%', '12%', '9%', '19%', '10%', '10%', '10%'];
            var colgroupHtml = printableColumns.map(function(column, index) {
                return '<col style="width:' + (columnWidths[index] || 'auto') + '">';
            }).join('');

            $('#inventory-print-frame').remove();
            var printFrame = $('<iframe>', {
                id: 'inventory-print-frame',
                title: 'Product Inventory Print'
            }).css({
                position: 'fixed',
                right: '0',
                bottom: '0',
                width: '0',
                height: '0',
                border: '0',
                opacity: '0',
                pointerEvents: 'none'
            }).appendTo('body')[0];

            var printDoc = printFrame.contentDocument || printFrame.contentWindow.document;
            printDoc.open();
            printDoc.write(`<!doctype html>
                <html>
                <head>
                    <title>Product Inventory</title>
                    <style>
                        @page { size: A4 landscape; margin: 5mm; }
                        * { box-sizing: border-box; }
                        body { margin: 0; font-family: Arial, sans-serif; color: #111827; }
                        h1 { margin: 0 0 3px; font-size: 16px; }
                        .meta { margin: 0 0 7px; color: #475569; font-size: 10px; }
                        table { width: 100%; border-collapse: collapse; table-layout: fixed; font-size: 8px; }
                        th, td { border: 1px solid #d1d5db; padding: 3px 4px; text-align: left; vertical-align: top; overflow-wrap: anywhere; word-break: break-word; }
                        th { background: #eef2ff; color: #0f172a; font-weight: 700; }
                        td:nth-child(1), th:nth-child(1),
                        td:nth-child(6), th:nth-child(6),
                        td:nth-child(7), th:nth-child(7),
                        td:nth-child(8), th:nth-child(8) { text-align: right; }
                        tr:nth-child(even) td { background: #f8fafc; }
                    </style>
                </head>
                <body>
                    <h1>Product Inventory</h1>
                    <p class="meta">Printed ${htmlEscape(printedAt)} &middot; ${rows.length} item(s)</p>
                    <table>
                        <colgroup>${colgroupHtml}</colgroup>
                        <thead><tr>${headerHtml}</tr></thead>
                        <tbody>${bodyRows || '<tr><td colspan="' + printableColumns.length + '">No products found.</td></tr>'}</tbody>
                    </table>
                </body>
                </html>`);
            printDoc.close();

            var cleanupPrintFrame = function() {
                setTimeout(function() {
                    $('#inventory-print-frame').remove();
                }, 250);
            };

            printFrame.contentWindow.onafterprint = cleanupPrintFrame;
            setTimeout(function() {
                printFrame.contentWindow.focus();
                printFrame.contentWindow.print();
                setTimeout(cleanupPrintFrame, 30000);
            }, 150);
        }

        // PREVENT RE-INITIALIZATION ERROR
        if ($.fn.DataTable.isDataTable('#products-table')) {
            $('#products-table').DataTable().destroy();
        }

        var table = $('#products-table').DataTable({
            dom: 'Bt',
            buttons: [
                { extend: 'excelHtml5', className: 'dt-excel d-none', title: 'Product_Inventory_List', exportOptions: { columns: ':not(.no-print)', modifier: { page: 'all', search: 'applied' } } },
                { extend: 'csvHtml5', className: 'dt-csv d-none', title: 'Product_Inventory_List', exportOptions: { columns: ':not(.no-print)', modifier: { page: 'all', search: 'applied' } } },
                { extend: 'pdfHtml5', className: 'dt-pdf d-none', title: 'Product Inventory List', orientation: 'landscape', pageSize: 'A4', exportOptions: { columns: ':not(.no-print)', modifier: { page: 'all', search: 'applied' } } }
            ],
            paging: false,
            info: false,
            searching: false,
            stateSave: false,
            stateLoadCallback: function() { return null; },
            deferRender: true,
            autoWidth: false,
            columnDefs: [
                { targets: [0, 9], orderable: false }
            ],
            language: {
                search: "",
                searchPlaceholder: "Search...",
                info: "Showing _START_ to _END_ of _TOTAL_ stock items",
                paginate: {
                    previous: "Previous",
                    next: "Next"
                }
            }
        });

        // Trigger Exports from Custom Dropdown
        $('#export_pdf').on('click', function(e) { e.preventDefault(); table.button('.dt-pdf').trigger(); });
        $('#inventory_print_btn').on('click', function(e) {
            e.preventDefault();
            printInventoryTable();
        });

        $(document).on('click', '.product-damage-btn', function() {
            var productId = String($(this).data('product-id') || '');
            var productName = String($(this).data('product-name') || 'Selected product');
            var availableStock = String($(this).data('available-stock') || '0');

            $('#damage-product-select').val(productId);
            $('#damage-product-select').closest('.product-lookup').find('.product-lookup-input').val(productName);
            $('#damage-product-select').closest('.product-lookup').find('.product-lookup-selected').text(productName);
            $('#damage-stock-note').text(productName + ' has ' + availableStock + ' available in the active branch.');
        });

        document.querySelectorAll('.product-lookup').forEach(function(lookup) {
            var input = lookup.querySelector('.product-lookup-input');
            var hidden = lookup.querySelector('.product-lookup-id');
            var results = lookup.querySelector('.product-lookup-results');
            var selected = lookup.querySelector('.product-lookup-selected');
            var timer;
            var requestNumber = 0;
            var loading = false;
            var currentPage = 0;
            var hasMore = false;

            var addProductOption = function(product) {
                var option = document.createElement('button');
                option.type = 'button';
                option.className = 'list-group-item list-group-item-action';
                option.setAttribute('role', 'option');
                option.textContent = product.name + (product.sku ? ' (' + product.sku + ')' : '');
                option.addEventListener('click', function() {
                    input.setCustomValidity('');
                    hidden.value = product.id;
                    input.value = option.textContent;
                    selected.textContent = 'Selected: ' + option.textContent;
                    results.replaceChildren();
                });
                results.appendChild(option);
            };

            var addLoadMoreOption = function(term) {
                if (!hasMore) return;
                var loadMore = document.createElement('button');
                loadMore.type = 'button';
                loadMore.className = 'list-group-item list-group-item-action text-center';
                loadMore.dataset.loadMore = 'true';
                loadMore.textContent = 'Load more products';
                loadMore.addEventListener('click', function() {
                    loadProducts(term, false);
                });
                results.appendChild(loadMore);
            };

            var loadProducts = function(term, reset) {
                if (loading && !reset) return;
                if (reset) {
                    currentPage = 0;
                    hasMore = false;
                    results.replaceChildren();
                    results.textContent = 'Loading products...';
                }

                var currentRequest = ++requestNumber;
                var requestedPage = reset ? 1 : currentPage + 1;
                loading = true;
                var url = new URL(lookup.dataset.searchUrl, window.location.origin);
                if (term) url.searchParams.set('q', term);
                url.searchParams.set('page', requestedPage);

                fetch(url, { credentials: 'same-origin', headers: { 'Accept': 'application/json' } })
                    .then(function(response) {
                        if (!response.ok) throw new Error('Product list failed to load. Please try again.');
                        if (!(response.headers.get('content-type') || '').includes('application/json')) {
                            throw new Error('Could not load products. Refresh the page and sign in again, then retry.');
                        }
                        return response.json();
                    })
                    .then(function(payload) {
                        if (currentRequest !== requestNumber) return;
                        loading = false;
                        if (reset) results.replaceChildren();
                        var existingLoadMore = results.querySelector('[data-load-more]');
                        if (existingLoadMore) existingLoadMore.remove();
                        if (!Array.isArray(payload.data) || payload.data.length === 0) {
                            if (reset) results.textContent = 'No matching products found.';
                            hasMore = false;
                            return;
                        }

                        payload.data.forEach(addProductOption);
                        currentPage = Number(payload.current_page || requestedPage);
                        hasMore = currentPage < Number(payload.last_page || currentPage);
                        addLoadMoreOption(term);
                    })
                    .catch(function(error) {
                        if (currentRequest !== requestNumber) return;
                        loading = false;
                        results.textContent = error.message || 'Product list failed to load. Please try again.';
                    });
            };

            input.addEventListener('focus', function() {
                if (hidden.value) return;
                if (!results.childElementCount) loadProducts(input.value.trim(), true);
            });

            var transferModal = lookup.closest('#transferStockModal');
            if (transferModal) {
                transferModal.addEventListener('shown.bs.modal', function() {
                    if (!hidden.value) loadProducts(input.value.trim(), true);
                });
            }

            results.addEventListener('scroll', function() {
                if (hasMore && !loading && results.scrollHeight - results.scrollTop - results.clientHeight < 32) {
                    var loadMore = results.querySelector('[data-load-more]');
                    if (loadMore) loadMore.click();
                }
            });

            input.addEventListener('input', function() {
                input.setCustomValidity('');
                hidden.value = '';
                selected.textContent = '';
                clearTimeout(timer);
                var term = input.value.trim();
                timer = setTimeout(function() {
                    loadProducts(term, true);
                }, 250);
            });
        });

        var transferAllProducts = document.getElementById('transfer-all-products');
        var transferAllStock = document.getElementById('transfer-all-stock');
        if (transferAllProducts) {
            var transferForm = transferAllProducts.closest('form');
            var productLookup = transferForm.querySelector('.product-lookup');
            var productLookupInput = productLookup.querySelector('.product-lookup-input');
            var productIdInput = productLookup.querySelector('.product-lookup-id');
            var quantityInput = transferForm.querySelector('[name="quantity"]');
            var transferSubmit = document.getElementById('transfer-stock-submit');
            var fromBranch = transferForm.querySelector('[name="from_branch_id"]');
            var toBranch = transferForm.querySelector('[name="to_branch_id"]');
            var syncTransferMode = function() {
                var bulkCatalogAdd = transferAllProducts.checked;
                var bulkStockTransfer = transferAllStock.checked;
                var bulkMode = bulkCatalogAdd || bulkStockTransfer;
                productLookup.hidden = bulkMode;
                productIdInput.required = !bulkMode;
                quantityInput.closest('.mb-0').hidden = bulkMode;
                quantityInput.required = !bulkMode;
                transferSubmit.textContent = bulkStockTransfer
                    ? 'Transfer All Stock'
                    : (bulkCatalogAdd ? 'Add All Products' : 'Transfer / Add Product');
            };
            var syncDestinationBranches = function() {
                if (fromBranch.value && fromBranch.value === toBranch.value) {
                    toBranch.value = '';
                }
                Array.from(toBranch.options).forEach(function(option) {
                    option.disabled = option.value !== '' && option.value === fromBranch.value;
                });
            };
            transferForm.addEventListener('submit', function(event) {
                if (transferAllStock.checked) {
                    var sourceName = fromBranch.options[fromBranch.selectedIndex]?.textContent || 'the source branch';
                    var destinationName = toBranch.options[toBranch.selectedIndex]?.textContent || 'the destination branch';
                    if (!window.confirm('Transfer the full available stock of all company products from ' + sourceName + ' to ' + destinationName + '?')) {
                        event.preventDefault();
                    }
                    return;
                }

                if (transferAllProducts.checked) return;

                if (!/^[1-9]\d*$/.test(productIdInput.value)) {
                    event.preventDefault();
                    productLookupInput.setCustomValidity('Select a product from the search results before submitting.');
                    productLookupInput.reportValidity();
                    return;
                }

                if (!quantityInput.value || !quantityInput.checkValidity()) {
                    event.preventDefault();
                    quantityInput.reportValidity();
                }
            });
            transferAllProducts.addEventListener('change', function() {
                if (transferAllProducts.checked) transferAllStock.checked = false;
                syncTransferMode();
            });
            transferAllStock.addEventListener('change', function() {
                if (transferAllStock.checked) transferAllProducts.checked = false;
                syncTransferMode();
            });
            fromBranch.addEventListener('change', syncDestinationBranches);
            syncDestinationBranches();
            syncTransferMode();
        }

        <?php if (session('stock_transfer_validation_failed')) { ?>
            var transferModal = document.getElementById('transferStockModal');
            if (transferModal && window.bootstrap) {
                bootstrap.Modal.getOrCreateInstance(transferModal).show();
            }
        <?php } ?>

        table.on('draw', syncVisibleProductChecks);
        syncBulkDeleteForm();
        syncVisibleProductChecks();

        var searchDebounce;
        var searchComposing = false;
        toolbarSearchInput.on('compositionstart', function() { searchComposing = true; clearTimeout(searchDebounce); });
        toolbarSearchInput.on('compositionend', function() { searchComposing = false; $(this).trigger('input'); });
        $('#inventory-toolbar-search-form').on('submit', function() { clearTimeout(searchDebounce); });
        toolbarSearchInput.on('input', function(event) {
            var query = this.value;
            clearTimeout(searchDebounce);
            if (searchComposing || event.originalEvent?.isComposing) return;
            searchDebounce = setTimeout(function() {
                if (document.querySelector('[data-server-pagination]')) {
                    document.getElementById('inventory-toolbar-search-form').requestSubmit();
                } else {
                    table.search(query).draw();
                }
            }, 1200);
        });

        $('#products-table').on('change', '.product-select-checkbox', function() {
            var id = String(this.value);
            if (this.checked) {
                selectedProductIds.add(id);
            } else {
                selectedProductIds.delete(id);
            }
            syncBulkDeleteForm();
            syncVisibleProductChecks();
        });

        $('#bulk-clear-selection').on('click', function() {
            selectedProductIds.clear();
            syncBulkDeleteForm();
            syncVisibleProductChecks();
        });

        selectAllProducts.on('change', function() {
            var pageChecks = currentPageProductChecks();
            var checked = this.checked;

            pageChecks.each(function() {
                var id = String(this.value);
                this.checked = checked;
                if (checked) {
                    selectedProductIds.add(id);
                } else {
                    selectedProductIds.delete(id);
                }
            });
            syncBulkDeleteForm();
            syncVisibleProductChecks();
        });

        bulkForm.on('submit', function(e) {
            if (selectedProductIds.size < 1) {
                e.preventDefault();
                alert('Select at least one stock item to delete.');
                return;
            }

            if (!confirm('Delete ' + selectedProductIds.size + ' selected stock item(s)? This cannot be undone.')) {
                e.preventDefault();
            }
        });

    });
</script>
@endpush
@endsection
