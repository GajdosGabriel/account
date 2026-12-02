@php
    /** @var \App\Models\LinkRequest $linkRequest */
    $approved = $linkRequest->status === \App\Models\LinkRequest::APPROVED;
    $organization = $linkRequest->organization;
    $product = $linkRequest->product->name;
@endphp

@component('emails.layout', [
    'supplier' => $supplier,
    'title' => $approved ? 'Prístup schválený' : 'Prístup zamietnutý',
    'preview' => 'Odpoveď na žiadosť o prístup k organizácii ' . $organization->name . '.',
    'accent' => '#0d9488',
])

    <p style="margin:0 0 6px; font-size:13px; color:#64748b;">Dobrý deň,</p>

    <h1 style="margin:0 0 6px; font-size:22px; line-height:1.25; font-weight:700; color:#0f172a; letter-spacing:-.4px;">
        {{ $approved ? 'Prístup schválený' : 'Prístup zamietnutý' }}
    </h1>

    <p style="margin:0; font-size:14px; line-height:1.6; color:#475569;">
        @if ($approved)
            Vaša žiadosť o prístup k organizácii <strong style="color:#0f172a;">{{ $organization->name }}</strong>
            bola schválená. Otvorte organizáciu v aplikácii {{ $product }} – fakturačné údaje sa v nej sprístupnia.
        @else
            Vaša žiadosť o prístup k organizácii <strong style="color:#0f172a;">{{ $organization->name }}</strong>
            v aplikácii {{ $product }} bola zamietnutá. Ak ide o omyl, ozvite sa priamo organizácii alebo nám.
        @endif
    </p>

@endcomponent
