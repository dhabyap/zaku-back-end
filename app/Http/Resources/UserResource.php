<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class UserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->full_name,
            'email' => $this->email,
            'role' => $this->role ?? 'user',
            'avatar_initial' => mb_strtoupper(mb_substr((string) $this->full_name, 0, 1)),
            'onboarding_completed' => $this->onboarding_completed,
            'onboarding_step' => $this->onboarding_step,
        ];
    }
}
