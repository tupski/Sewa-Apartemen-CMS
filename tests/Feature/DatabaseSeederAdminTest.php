<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DatabaseSeederAdminTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Regression: `migrate --seed` used to create the admin account without
     * assigning the super-admin role, so the seeded admin could log in but
     * was rejected by the `admin` middleware on every admin route.
     */
    public function test_seeded_admin_has_admin_role_and_can_open_dashboard(): void
    {
        $this->seed(DatabaseSeeder::class);

        $admin = User::where('email', 'admin@sewaapartemen.com')->first();

        $this->assertNotNull($admin, 'DatabaseSeeder did not create the admin user.');
        $this->assertTrue(
            $admin->isAdmin(),
            'Seeded admin has no super-admin/admin role and cannot enter the admin panel.'
        );

        $this->actingAs($admin)->get(route('dashboard'))->assertOk();
    }
}
