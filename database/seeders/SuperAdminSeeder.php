<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

class SuperAdminSeeder extends Seeder
{
    /**
     * Run the database seeds.
     */
    public function run(): void
    {
        // Define super admin credentials
        $email = 'superadmin@salam.id';
        $name = 'Super Admin Platform';
        $password = 'StrongPassword123!';

        $existing = User::where('email', $email)->first();
        if ($existing) {
            $existing->update([
                'role' => 'super_admin',
                'status' => 'active',
            ]);
            $this->command->info('Super admin role updated: ' . $email);
            return;
        }

        // Create the super admin user
        User::create([
            'name' => $name,
            'email' => $email,
            'password' => Hash::make($password),
            'role' => 'super_admin',
            'status' => 'active',
        ]);

        $this->command->info('Super admin created: ' . $email);
    }
}
?>