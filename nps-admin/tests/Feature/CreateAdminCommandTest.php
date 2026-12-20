<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class CreateAdminCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_existing_admin_password_is_not_reset_without_force(): void
    {
        $this->artisan('nps:admin', [
            'email' => 'admin@example.com',
            '--password' => 'InitialPass123!',
        ])->assertSuccessful();

        $hash = User::where('email', 'admin@example.com')->value('password');
        $this->assertTrue(Hash::check('InitialPass123!', $hash));

        $this->artisan('nps:admin', [
            'email' => 'admin@example.com',
            '--password' => 'OtherPass123!',
        ])->assertSuccessful();

        $this->assertSame($hash, User::where('email', 'admin@example.com')->value('password'));
        $this->assertTrue(User::where('email', 'admin@example.com')->value('is_admin'));

        $this->artisan('nps:admin', [
            'email' => 'admin@example.com',
            '--password' => 'OtherPass123!',
            '--force' => true,
        ])->assertSuccessful();

        $updated = User::where('email', 'admin@example.com')->value('password');
        $this->assertNotSame($hash, $updated);
        $this->assertTrue(Hash::check('OtherPass123!', $updated));
    }
}
