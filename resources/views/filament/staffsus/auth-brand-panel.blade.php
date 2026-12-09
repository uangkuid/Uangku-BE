{{-- Design `Auth Brand Panel` for the staffsus guest pages; laid out by components/auth.css. --}}
<section class="uk-auth-brand" aria-label="{{ __('staffsus/brand.panel_label') }}">
    @include('filament.staffsus.partials.shape-cookie', ['class' => 'uk-auth-brand-shape uk-auth-brand-shape-cookie'])
    @include('filament.staffsus.partials.shape-clover', ['class' => 'uk-auth-brand-shape uk-auth-brand-shape-clover'])

    <div class="uk-auth-brand-head">
        <img src="{{ asset('images/logo.svg') }}" alt="Uangku" width="144" height="36" class="uk-auth-brand-logo">
        <span class="uk-staff-tag">{{ __('staffsus/brand.staff_tag') }}</span>
    </div>

    <div class="uk-auth-brand-copy">
        <p class="uk-auth-brand-title">{{ __('staffsus/brand.title') }}</p>
        <p class="uk-auth-brand-body">{{ __('staffsus/brand.body') }}</p>
        <ul class="uk-auth-brand-points">
            <li class="uk-auth-brand-point">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <rect x="5" y="11" width="14" height="9" rx="3" />
                    <path d="M8 11V8a4 4 0 0 1 8 0v3" />
                </svg>
                {{ __('staffsus/brand.points.encrypted') }}
            </li>
            <li class="uk-auth-brand-point">
                <svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M12 3 4 6v6c0 4.5 3.4 8.3 8 9 4.6-.7 8-4.5 8-9V6z" />
                    <path d="m9 12 2 2 4-4" />
                </svg>
                {{ __('staffsus/brand.points.zero_knowledge') }}
            </li>
        </ul>
    </div>
</section>
