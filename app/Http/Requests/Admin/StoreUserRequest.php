<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rules\Password;

class StoreUserRequest extends UserRequest
{
    public function rules(): array
    {
        return array_merge($this->profileRules(), [
            // CU8: same rule as an admin reset and the user's own change; it was min:8 only.
            'password' => ['required', 'string', 'max:255', Password::min(10)->letters()->mixedCase()->numbers()->symbols()],
        ]);
    }
}
