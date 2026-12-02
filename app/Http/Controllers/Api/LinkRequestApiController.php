<?php

namespace App\Http\Controllers\Api;

use App\Models\LinkRequest;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LinkRequestApiController extends ApiController
{
    /** Stav žiadosti. Uuid firmy sa prezradí až po schválení. */
    public function show(Request $request, LinkRequest $linkRequest): JsonResponse
    {
        abort_unless($linkRequest->product_id === $this->product($request)->id, 404);

        return response()->json(['data' => self::present($linkRequest)]);
    }

    /**
     * @return array<string, mixed>
     */
    public static function present(LinkRequest $linkRequest): array
    {
        return [
            'request_id' => $linkRequest->uuid,
            'status' => $linkRequest->status,
            'delivery' => $linkRequest->delivery,
            'organization_id' => $linkRequest->status === LinkRequest::APPROVED
                ? $linkRequest->organization->uuid
                : null,
        ];
    }
}
