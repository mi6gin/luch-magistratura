<?php

namespace Tests;

use App\Models\User;
use Illuminate\Contracts\Auth\Authenticatable as UserContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;

abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected User $user;

    protected int $branchId = 1;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::create([
            'name' => 'Test Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'is_admin' => true,
        ]);
        $this->user->branches()->attach($this->branchId, ['role' => 'admin']);
        $this->actingAs($this->user);
    }

    public function actingAs(UserContract $user, $guard = null)
    {
        $guardName = $guard ?: config('auth.defaults.guard', 'web');
        session()->forget('password_hash_'.$guardName);

        return parent::actingAs($user, $guard);
    }

    protected function branchHeaders(?int $branchId = null): array
    {
        return ['X-Branch-ID' => (string) ($branchId ?? $this->branchId)];
    }
}
