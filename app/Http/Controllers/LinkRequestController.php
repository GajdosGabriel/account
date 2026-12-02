<?php

namespace App\Http\Controllers;

use App\Models\LinkRequest;
use App\Models\Organization;
use App\Services\Linking\LinkRequestService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Rozhodnutie o žiadosti o napojenie.
 *
 * `review` a `answer` otvára majiteľ firmy z e-mailu – nie je prihlásený,
 * autentizáciu rieši podpis v adrese. Samotné otvorenie odkazu nič nemení:
 * poštové skenery odkazy klikajú samy. `decide` patrí prevádzkovateľovi.
 */
class LinkRequestController extends Controller
{
    public function __construct(private readonly LinkRequestService $requests) {}

    public function review(Request $request, LinkRequest $linkRequest): Response
    {
        return Inertia::render('Public/LinkRequest', [
            'organization' => $linkRequest->organization->name,
            'ico' => $linkRequest->organization->ico,
            'product' => $linkRequest->product->name,
            'requester_name' => $linkRequest->requester_name,
            'requester_email' => $linkRequest->requester_email,
            'status' => $linkRequest->status,
            // Podpis platí pre celú adresu, formulár ju preto posiela späť.
            'action' => $request->getRequestUri(),
        ]);
    }

    public function answer(Request $request, LinkRequest $linkRequest): RedirectResponse
    {
        $this->apply($linkRequest, $this->decision($request));

        return redirect()->to($request->getRequestUri());
    }

    public function decide(Request $request, Organization $organization, LinkRequest $linkRequest): RedirectResponse
    {
        $this->authorize('update', $organization);
        abort_unless($linkRequest->organization_id === $organization->id, 404);

        return $this->apply($linkRequest, $this->decision($request))
            ? back()->with('success', __('flash.link_request.decided'))
            : back()->with('error', __('flash.link_request.already_decided'));
    }

    private function decision(Request $request): string
    {
        return $request->validate(['decision' => ['required', 'in:approve,reject']])['decision'];
    }

    private function apply(LinkRequest $linkRequest, string $decision): bool
    {
        return $decision === 'approve'
            ? $this->requests->approve($linkRequest)
            : $this->requests->reject($linkRequest);
    }
}
