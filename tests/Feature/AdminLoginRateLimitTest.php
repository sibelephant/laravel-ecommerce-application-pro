<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminLoginRateLimitTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_admin_logins_are_throttled_by_email_and_ip(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from('/admin/login')
                ->post('/admin/login', [
                    'email' => 'admin@example.test',
                    'password' => 'wrong-password',
                ])
                ->assertRedirect('/admin/login')
                ->assertSessionHasErrors(['email' => 'Invalid email or password.']);
        }

        $this->from('/admin/login')
            ->post('/admin/login', [
                'email' => 'admin@example.test',
                'password' => 'wrong-password',
            ])
            ->assertRedirect('/admin/login')
            ->assertSessionHasErrors('email');
        $this->assertStringStartsWith('Too many login attempts.', session('errors')->first('email'));

        $this->from('/admin/login')
            ->post('/admin/login', [
                'email' => 'other@example.test',
                'password' => 'wrong-password',
            ])
            ->assertRedirect('/admin/login')
            ->assertSessionHasErrors(['email' => 'Invalid email or password.']);
    }

    public function test_successful_admin_login_clears_the_attempt_counter(): void
    {
        $admin = Admin::create([
            'name' => 'Admin',
            'email' => 'admin@example.test',
            'password' => Hash::make('correct-password'),
        ]);

        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->from('/admin/login')
                ->post('/admin/login', [
                    'email' => $admin->email,
                    'password' => 'wrong-password',
                ])
                ->assertRedirect('/admin/login');
        }

        $this->post('/admin/login', [
            'email' => $admin->email,
            'password' => 'correct-password',
        ])->assertRedirect(route('admin.dashboard'));

        $this->get('/admin/logout')->assertRedirect(route('admin.login'));

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->from('/admin/login')
                ->post('/admin/login', [
                    'email' => $admin->email,
                    'password' => 'wrong-password',
                ])
                ->assertSessionHasErrors(['email' => 'Invalid email or password.']);
        }
    }
}
