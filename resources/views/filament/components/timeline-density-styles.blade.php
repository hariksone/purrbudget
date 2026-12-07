<style>
    .fi-ta-timeline {
        padding-block: 0.75rem;
    }

    .ftv-shell,
    .ftv-root {
        gap: 0.875rem;
    }

    .ftv-group {
        gap: 0.5rem;
    }

    .ftv-group-body {
        padding-left: 2.5rem;
    }

    .ftv-items {
        gap: 0.625rem;
    }

    .ftv-group:focus-within,
    .ftv-group:has(.fi-dropdown-panel:not([style*="display: none"])) {
        position: relative;
        z-index: 30;
    }

    .ftv-item:focus-within,
    .ftv-item:has(.fi-dropdown-panel:not([style*="display: none"])) {
        z-index: 30;
    }

    .ftv-card {
        padding: 0.75rem 1rem;
        border-radius: 16px;
        border: 1px solid var(--mur-border, rgba(28, 25, 23, 0.08));
        background: var(--mur-surface, #ffffff);
        transition: border-color 140ms ease, box-shadow 140ms ease;
    }

    .ftv-card:hover {
        border-color: var(--mur-border-strong, rgba(77, 124, 63, 0.35));
        box-shadow: 0 8px 20px -16px rgba(28, 25, 23, 0.25);
    }

    .dark .ftv-card {
        background: var(--mur-surface-soft, #1f241f);
        border-color: rgba(255, 255, 255, 0.08);
    }

    .ftv-card-with-actions {
        padding-right: 3.25rem;
    }

    .ftv-card-actions {
        top: 0;
        bottom: 0;
        right: 0.625rem;
    }

    .ftv-item-dot {
        top: 1.55rem;
        background: var(--mur-brand, #4d7c3f);
        box-shadow: 0 0 0 4px var(--mur-brand-soft, rgba(77, 124, 63, 0.14));
    }

    .ftv-item-caret {
        top: 1.5rem;
    }

    .dark .ftv-date-primary {
        color: #f5f5f4;
    }

    .dark .ftv-date-secondary {
        color: #a8a29e;
    }

    .ftv-date-button,
    .ftv-date-primary {
        width: 100%;
    }

    .mur-day-header {
        display: flex;
        align-items: baseline;
        justify-content: space-between;
        gap: 12px;
        width: 100%;
    }

    .mur-day-header__totals {
        display: inline-flex;
        align-items: baseline;
        gap: 8px;
        flex-shrink: 0;
        font-size: 0.8125rem;
        font-weight: 600;
        font-variant-numeric: tabular-nums;
        letter-spacing: -0.015em;
    }

    .mur-day-header__amount--income {
        color: #15803d;
    }

    .dark .mur-day-header__amount--income {
        color: #4ade80;
    }

    .mur-day-header__amount--expense {
        color: #be123c;
    }

    .dark .mur-day-header__amount--expense {
        color: #fb7185;
    }
</style>
