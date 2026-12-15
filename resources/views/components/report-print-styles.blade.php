{{-- A report printed (or saved as PDF from the print dialog) shows its figures only. --}}
<style>
    @media print {
        .fi-main-sidebar, .fi-sidebar, .fi-topbar-ctn, .fi-topbar, .fi-header-actions-ctn, .fi-layout-sidebar-toggle-btn-ctn, .fi-sidebar-close-overlay, .fi-report-filters { display: none !important; }
        .fi-main-ctn, .fi-main { margin: 0 !important; padding: 0 !important; max-width: none !important; }
        .fi-section { break-inside: avoid; box-shadow: none !important; }
        body { background: #fff !important; }
    }
</style>
