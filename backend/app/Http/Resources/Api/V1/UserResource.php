<?php

namespace App\Http\Resources\Api\V1;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** Representation publique : sans `role` ni `status` (voir `exposeRole` pour /me). */
class UserResource extends JsonResource
{
    public static $wrap = null;

    private bool $exposeRole = false;

    public function withRole(): static
    {
        $this->exposeRole = true;

        return $this;
    }

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'created_at' => $this->created_at?->toIso8601String(),
        ] + ($this->exposeRole ? ['role' => $this->role] : []);
    }
}
