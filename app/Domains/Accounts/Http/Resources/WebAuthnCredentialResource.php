<?php

namespace App\Domains\Accounts\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class WebAuthnCredentialResource extends JsonResource
{
    /**
     * @param  Request  $request
     * @return array<string, mixed>
     */
    public function toArray($request): array
    {
        $cred = $this->resource;

        return [
            'id' => $cred->id,
            'name' => $cred->name,
            'aaguid' => $cred->aaguid,
            'transports' => $cred->transports ?? [],
            'last_used_at' => $cred->last_used_at?->toIso8601String(),
            'created_at' => $cred->created_at?->toIso8601String(),
        ];
    }
}
