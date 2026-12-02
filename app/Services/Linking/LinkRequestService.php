<?php

namespace App\Services\Linking;

use App\Mail\LinkRequestDecisionMail;
use App\Mail\LinkRequestMail;
use App\Models\AuditLog;
use App\Models\LinkRequest;
use App\Models\Organization;
use App\Models\Product;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;

/**
 * Napojenie projektu na firmu, ktorú už Account pozná, so súhlasom firmy.
 *
 * Používateľov projektov Account neeviduje, takže „majiteľ“ je tu fakturačný
 * e-mail firmy. Keď firma žiadny nemá, žiadosť vybaví prevádzkovateľ
 * Accountu v back-office.
 */
class LinkRequestService
{
    /** Musí o napojenie tento projekt žiadať? */
    public function requiresApproval(Organization $organization, Product $product, ?string $externalRef): bool
    {
        if (! in_array($product->key, config('linking.approval_products', []), true)) {
            return false;
        }

        $link = $organization->products()->whereKey($product->id)->first();

        if ($link === null) {
            return true;
        }

        // Projekt firmu už má, ale pre iný svoj záznam (v samospráve inú
        // organizáciu) – schválenie jedného neplatí pre druhého. Väzba bez
        // `external_ref` vznikla ručne v back-office.
        $linkedRef = $link->pivot->external_ref;

        return filled($linkedRef) && filled($externalRef) && $linkedRef !== $externalRef;
    }

    /**
     * Založí žiadosť, alebo vráti už rozbehnutú, a podľa potreby pošle e-mail.
     *
     * @throws ValidationException keď firme dnes prišlo priveľa žiadostí
     */
    public function open(
        Organization $organization,
        Product $product,
        ?string $externalRef,
        ?string $requesterName,
        ?string $requesterEmail,
    ): LinkRequest {
        $last = LinkRequest::query()
            ->where('organization_id', $organization->id)
            ->where('product_id', $product->id)
            ->where('external_ref', $externalRef)
            ->latest('id')
            ->first();

        if ($last?->status === LinkRequest::REJECTED
            && $last->decided_at?->gt(now()->subDays(config('linking.retry_after_rejection_days')))) {
            return $last;
        }

        if ($last?->isPending()) {
            $last->fill(array_filter([
                'requester_name' => $requesterName,
                'requester_email' => $requesterEmail,
            ]))->save();

            if ($last->notified_at === null || $last->notified_at->lte(now()->subHours(config('linking.resend_after_hours')))) {
                $this->notify($last);
            }

            return $last;
        }

        $recent = LinkRequest::query()
            ->where('organization_id', $organization->id)
            ->where('created_at', '>', now()->subDay())
            ->count();

        if ($recent >= config('linking.daily_limit_per_organization')) {
            throw ValidationException::withMessages(['ico' => __('messages.link_request.too_many')]);
        }

        $request = LinkRequest::create([
            'organization_id' => $organization->id,
            'product_id' => $product->id,
            'external_ref' => $externalRef,
            'requester_name' => $requesterName,
            'requester_email' => $requesterEmail,
            'delivery' => filled($organization->billingEmail()) ? LinkRequest::TO_OWNER : LinkRequest::TO_OPERATOR,
        ]);

        AuditLog::record(
            'organization.link.requested',
            $organization,
            ['product' => $product->key, 'requester' => $requesterEmail],
            $organization->id,
            $product->id,
        );

        $this->notify($request);

        return $request;
    }

    /** Schválenie: až teraz vzniká väzba, takže projekt uvidí údaje firmy. */
    public function approve(LinkRequest $request): bool
    {
        if (! $request->isPending()) {
            return false;
        }

        DB::transaction(function () use ($request) {
            $organization = $request->organization;

            if ($organization->trashed()) {
                $organization->restore();
            }

            $organization->linkTo($request->product, $request->external_ref);
            $this->decide($request, LinkRequest::APPROVED);

            // Väzba projektu na firmu je jedna – ostatné žiadosti toho istého
            // projektu už nemá čo schváliť.
            LinkRequest::query()
                ->where('organization_id', $organization->id)
                ->where('product_id', $request->product_id)
                ->where('status', LinkRequest::PENDING)
                ->update(['status' => LinkRequest::REJECTED, 'decided_at' => now()]);
        });

        $this->informRequester($request);

        return true;
    }

    public function reject(LinkRequest $request): bool
    {
        if (! $request->isPending()) {
            return false;
        }

        $this->decide($request, LinkRequest::REJECTED);
        $this->informRequester($request);

        return true;
    }

    protected function decide(LinkRequest $request, string $status): void
    {
        $request->forceFill([
            'status' => $status,
            'decided_at' => now(),
            'decided_by_user_id' => auth()->id(),
        ])->save();

        AuditLog::record(
            'organization.link.'.$status,
            $request->organization,
            ['product' => $request->product->key, 'requester' => $request->requester_email],
            $request->organization_id,
            $request->product_id,
        );
    }

    /**
     * E-mail tomu, kto má rozhodnúť. Zlyhanie požiadavku nezhodí – žiadosť
     * ostane v back-office a ďalší pokus projektu e-mail pošle znova.
     */
    protected function notify(LinkRequest $request): void
    {
        $organization = $request->organization;

        try {
            if ($request->delivery === LinkRequest::TO_OWNER && filled($organization->billingEmail())) {
                Mail::to($organization->billingEmail())->send(new LinkRequestMail($request, $this->reviewUrl($request)));
            } else {
                foreach (User::query()->pluck('email') as $email) {
                    Mail::to($email)->send(new LinkRequestMail($request, route('organizations.show', $organization)));
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Ziadost o napojenie sa nepodarilo odoslat', [
                'link_request' => $request->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $request->forceFill(['notified_at' => now()])->save();
    }

    protected function informRequester(LinkRequest $request): void
    {
        if (blank($request->requester_email)) {
            return;
        }

        try {
            Mail::to($request->requester_email)->send(new LinkRequestDecisionMail($request));
        } catch (\Throwable $e) {
            Log::warning('Rozhodnutie o napojeni sa nepodarilo odoslat', [
                'link_request' => $request->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function reviewUrl(LinkRequest $request): string
    {
        return URL::temporarySignedRoute(
            'link-requests.review',
            now()->addDays(config('linking.link_ttl_days')),
            ['linkRequest' => $request->uuid],
        );
    }
}
