{{--
    A page for people searching for studio software by discipline (decision 60): aerial-studio-software
    and pole-studio-software. Each page passes its own words; the price comes from the billing settings.
    Needs: $route, $eyebrow, $headline, $accent, $lead, $points, $extras, $faqs, $other, $ogTitle, $ogDescription.
--}}
@push('head')
    <link rel="canonical" href="{{ route($route) }}">
    <meta property="og:type" content="website">
    <meta property="og:site_name" content="Loft">
    <meta property="og:url" content="{{ route($route) }}">
    <meta property="og:title" content="{{ $ogTitle }}">
    <meta property="og:description" content="{{ $ogDescription }}">
    <meta property="og:image" content="{{ asset('images/og/loft-home.jpg') }}">
    <meta property="og:image:width" content="1200">
    <meta property="og:image:height" content="630">
    <meta name="twitter:card" content="summary_large_image">
    <script type="application/ld+json">{!! json_encode([
        '@context' => 'https://schema.org',
        '@graph' => [
            [
                '@type' => 'SoftwareApplication',
                'name' => 'Loft',
                'url' => route('home'),
                'applicationCategory' => 'BusinessApplication',
                'operatingSystem' => 'Web',
                'offers' => ['@type' => 'Offer', 'price' => number_format($monthly, 2, '.', ''), 'priceCurrency' => $currency],
            ],
            [
                '@type' => 'FAQPage',
                'mainEntity' => array_map(fn ($f) => ['@type' => 'Question', 'name' => $f['q'], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $f['a']]], $faqs),
            ],
        ],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) !!}</script>
@endpush

<section class="owners-hero niche-hero" aria-labelledby="niche-title">
    <span class="eyebrow"><x-icon name="sparkles" /> {{ $eyebrow }}</span>
    <h1 id="niche-title">{{ $headline }} <span class="gradient-text">{{ $accent }}</span></h1>
    <p class="lead">{{ $lead }}</p>
    <div class="actions">
        <a class="btn btn-large" href="{{ route('demo') }}">See it with a sample studio <x-icon name="arrow-right" /></a>
        <a class="btn btn-large btn-secondary" href="{{ route('signup') }}">Start free for {{ $trialDays }} days</a>
    </div>
    <p class="hero-note"><span><x-icon name="check" /> No card needed</span><span><x-icon name="check" /> We move your members over</span><span><x-icon name="check" /> Cancel any time</span></p>
</section>

<section class="owners-points" aria-label="What Loft does">
    @foreach ($points as $point)
        <article @class(['owners-point', 'owners-point-text' => ! isset($point['img'])])>
            <div>
                <span class="feature-icon"><x-icon :name="$point['icon']" /></span>
                <h2>{{ $point['title'] }}</h2>
                <p>{{ $point['body'] }}</p>
            </div>
            @isset($point['img'])
                <figure @class(['shot', 'shot-phone owners-phone' => $point['phone'] ?? false, 'shot-window' => ! ($point['phone'] ?? false)])>
                    <img src="{{ asset('images/home/'.$point['img']) }}" width="{{ $point['w'] }}" height="{{ $point['h'] }}" loading="lazy" alt="{{ $point['alt'] }}">
                </figure>
            @endisset
        </article>
    @endforeach
</section>

<section class="niche-extras card" aria-labelledby="niche-extras-title">
    <h2 id="niche-extras-title">Also included</h2>
    <ul class="ticks">
        @foreach ($extras as $extra)
            <li><x-icon name="check" /> {{ $extra }}</li>
        @endforeach
    </ul>
</section>

<section class="owners-price card" aria-labelledby="niche-price-title">
    <h2 id="niche-price-title">{{ $price }} a month. <span class="gradient-text">Everything included.</span></h2>
    <ul class="ticks">
        <li><x-icon name="check" /> Unlimited members, staff and classes</li>
        <li><x-icon name="check" /> Free for {{ $trialDays }} days, no card needed</li>
        <li><x-icon name="check" /> {{ $fee > 0 ? 'Loft adds '.rtrim(rtrim(number_format($fee, 2), '0'), '.').'% to card sales' : 'Nothing taken from your sales' }}, and your price stays the same for as long as you subscribe</li>
    </ul>
    <div class="actions">
        <a class="btn btn-large" href="{{ route('demo') }}">See it with a sample studio</a>
        <a class="btn btn-large btn-secondary" href="{{ route('pricing') }}">See pricing</a>
    </div>
</section>

<section class="owners-faq" aria-labelledby="niche-faq-title">
    <h2 id="niche-faq-title">Questions owners ask</h2>
    <div class="faq-list">
        @foreach ($faqs as $i => $faq)
            <details @if ($i === 0) open @endif>
                <summary>{{ $faq['q'] }}</summary>
                <p>{{ $faq['a'] }}</p>
            </details>
        @endforeach
    </div>
    <p class="small muted">Something else? Email <a href="mailto:{{ $supportEmail }}">{{ $supportEmail }}</a> and a person will answer. {{ $other['text'] }} <a href="{{ route($other['route']) }}">{{ $other['label'] }}</a>.</p>
</section>
