@php
    /** @var \App\Models\LinkRequest $linkRequest */
    $organization = $linkRequest->organization;
    $product = $linkRequest->product->name;
    $requester = trim($linkRequest->requester_name.($linkRequest->requester_email ? ' ('.$linkRequest->requester_email.')' : ''));
@endphp

@component('emails.layout', [
    'supplier' => $supplier,
    'title' => 'Žiadosť o prístup k organizácii',
    'preview' => 'Niekto žiada sprístupniť organizáciu ' . $organization->name . ' v aplikácii ' . $product . '.',
    'accent' => '#0d9488',
])

    <p style="margin:0 0 6px; font-size:13px; color:#64748b;">Dobrý deň,</p>

    <h1 style="margin:0 0 6px; font-size:22px; line-height:1.25; font-weight:700; color:#0f172a; letter-spacing:-.4px;">
        Žiadosť o prístup k organizácii
    </h1>

    <p style="margin:0 0 22px; font-size:14px; line-height:1.6; color:#475569;">
        {{ $requester !== '' ? $requester : 'Používateľ' }} žiada sprístupniť organizáciu
        <strong style="color:#0f172a;">{{ $organization->name }}</strong> (IČO {{ $organization->ico }})
        v aplikácii <strong style="color:#0f172a;">{{ $product }}</strong>.
        Po schválení uvidí a bude môcť upravovať jej fakturačné údaje.
    </p>

    <table role="presentation" cellpadding="0" cellspacing="0" border="0" style="margin:0 0 22px;">
        <tr>
            <td style="border-radius:10px; background:#0d9488;">
                <a href="{{ $url }}"
                   style="display:inline-block; padding:13px 26px; font-size:15px; font-weight:600;
                          color:#ffffff; text-decoration:none; border-radius:10px;">
                    Rozhodnúť o žiadosti
                </a>
            </td>
        </tr>
    </table>

    <p style="margin:0; font-size:13px; line-height:1.6; color:#94a3b8;">
        Ak žiadateľa nepoznáte, žiadosť zamietnite alebo e-mail ignorujte – bez schválenia
        sa k údajom nedostane.
    </p>

@endcomponent
