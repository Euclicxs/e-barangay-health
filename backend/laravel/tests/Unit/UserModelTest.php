<?php

namespace Tests\Unit;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserModelTest extends TestCase
{
    public function test_user_model_uses_the_existing_password_hash_column(): void
    {
        $user = new User();
        $user->setRawAttributes(['password_hash' => 'test-hash']);

        $this->assertSame('password_hash', $user->getAuthPasswordName());
        $this->assertSame('test-hash', $user->getAuthPassword());
        $this->assertArrayNotHasKey('password_hash', $user->toArray());
    }

    public function test_password_hashing_uses_argon2id(): void
    {
        $password = 'laravel-test-password';
        $hash = Hash::make($password);

        $this->assertStringStartsWith('$argon2id$', $hash);
        $this->assertTrue(Hash::check($password, $hash));
    }
}
