<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // Create admin user for testing
        $admin = User::factory()->create([
            'name' => 'Admin User',
            'email' => 'admin@sewaapartemen.com',
            'email_verified_at' => now(),
        ]);

        // Run role seeder, setting seeder, amenity + POI category master data
        $this->call([
            RoleSeeder::class,
            SettingSeeder::class,
            AmenitySeeder::class,
            PlaceCategorySeeder::class,
            BlogCategorySeeder::class,
            PropertySeeder::class,
            PostSeeder::class,
        ]);

        // The seeded admin must actually be able to enter the admin panel:
        // the `admin` middleware requires the super-admin/admin role, while
        // RoleSeeder only creates the roles without assigning them. Without
        // this, `migrate --seed` produces an account that can log in but is
        // rejected by every admin route.
        $superAdminRole = Role::where('slug', 'super-admin')->first();

        if ($superAdminRole) {
            $admin->roles()->syncWithoutDetaching([
                $superAdminRole->id => ['model_type' => User::class],
            ]);
        }
    }
}
