@if (config('services.turnstile.site_key'))
    <div class="cf-turnstile my-3" data-sitekey="{{ config('services.turnstile.site_key') }}"></div>
    @once
        <script src="https://challenges.cloudflare.com/turnstile/v0/api.js" async defer></script>
    @endonce
@endif
