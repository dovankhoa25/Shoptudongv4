<?php

namespace App\Http\Resources\Api;

use Illuminate\Http\Request;

// Internal tool responses may contain dealer receipt data; customer resources never do.
final class AppCarotRechargeResource extends CarotRechargeResource
{
    public function toArray(Request $request): array
    {
        return [...parent::toArray($request),
            'provider_balance_after' => $this->provider_balance_after === null ? null : (float) $this->provider_balance_after,
            'message' => $this->message, 'api_response' => $this->api_response];
    }
}
