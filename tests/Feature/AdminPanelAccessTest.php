<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPanelAccessTest extends TestCase
{
    use RefreshDatabase;

    private const PATHS = ['/admin', '/admin/products', '/admin/set-reviews', '/admin/bundles'];

    public function test_registered_customer_cannot_open_admin_panel(): void
    {
        $this->postJson('/api/auth/register', [
            'name' => 'Cust', 'email' => 'cust@example.test',
            'password' => 'password123', 'password_confirmation' => 'password123',
        ])->assertCreated();

        $this->actingAs(User::where('email', 'cust@example.test')->firstOrFail());

        foreach (self::PATHS as $path) {
            $this->get($path)->assertStatus(403);
        }
    }

    public function test_admin_can_open_admin_panel(): void
    {
        $admin = User::factory()->create();
        $admin->forceFill(['is_admin' => true])->save();
        $this->actingAs($admin);

        foreach (self::PATHS as $path) {
            $this->get($path)->assertOk();
        }
    }
}
