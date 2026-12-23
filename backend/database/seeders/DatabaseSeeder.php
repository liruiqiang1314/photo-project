<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use App\Models\User;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        // 单管理员：来自环境变量（.env: ADMIN_EMAIL / ADMIN_PASSWORD）
        $email = env('ADMIN_EMAIL', 'admin@example.com');
        $password = env('ADMIN_PASSWORD', 'change-me-now');
        User::updateOrCreate(
            ['email' => $email],
            ['name' => 'admin', 'password' => Hash::make($password)]
        );
    }
}
