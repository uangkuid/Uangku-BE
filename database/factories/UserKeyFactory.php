<?php

namespace Database\Factories;

use App\Helpers\EncryptionHelper;
use App\Models\User;
use App\Models\UserKey;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<UserKey>
 */
class UserKeyFactory extends Factory
{
    public function definition(): array
    {
        return [
            'users' => User::factory(),
            'public_key' => base64_encode('fake-public-key'),
            'sign_public_key' => base64_encode('fake-sign-public-key'),
            'private_key' => base64_encode('fake-wrapped-private-key'),
            'wrapped_sign_private_key' => base64_encode('fake-wrapped-sign-private-key'),
            'salt' => base64_encode(random_bytes(16)),
            'iterations' => EncryptionHelper::PBKDF2_ITERATIONS,
            'hashed_pin' => null,
        ];
    }
}
