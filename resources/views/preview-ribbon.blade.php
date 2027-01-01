<div
    data-capell-preview-ribbon
    role="status"
    style="
        position: relative;
        width: 100%;
        box-sizing: border-box;
        text-align: center;
        padding: 0.5rem 0.75rem;
        background: #111827;
        color: #ffffff;
        font:
            600 0.8125rem/1.25 system-ui,
            -apple-system,
            BlinkMacSystemFont,
            'Segoe UI',
            sans-serif;
        pointer-events: none;
    "
>
    {{ __('capell-filament-peek::actions.preview.ribbon') }}

    @unless (config('capell-filament-peek.preview.allow_iframe_pointer_events', false))
        {{-- The page scrolls, but a link does not leave the preview and a form is not sent. --}}
        <style
            @if (filled($cspNonce = \Illuminate\Support\Facades\Vite::cspNonce())) nonce="{{ $cspNonce }}" @endif
        >
            body,
            body * {
                pointer-events: none !important;
            }
        </style>
    @endunless
</div>
