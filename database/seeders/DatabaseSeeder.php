<?php

namespace Database\Seeders;

use App\Models\CanteenStatus;
use App\Models\Menu;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        $isDev = app()->environment(['local', 'testing']);
        $adminPassword = $isDev ? 'admin1234' : Str::random(20);

        $admin = User::firstOrCreate(
            ['email' => 'admin_kantin@gmail.com'],
            [
                'name' => 'Admin Kantin',
                'no_hp' => '081234567890',
                'password' => Hash::make($adminPassword),
            ]
        );

        if ($admin->role !== 'admin') {
            $admin->role = 'admin';
            $admin->save();
        }

        if ($admin->wasRecentlyCreated && ! $isDev) {
            $this->command?->warn("Kata sandi admin (catat sekarang, tidak ditampilkan lagi): {$adminPassword}");
        }

        if ($isDev) {
            User::firstOrCreate(
                ['email' => 'customer@gmail.com'],
                [
                    'name' => 'Customer',
                    'no_hp' => '081298765432',
                    'password' => Hash::make('customer1234'),
                ]
            );
        }

        $menus = [
            ['nama' => 'Nasi Goreng',     'kategori' => 'makanan', 'harga' => 10000, 'stok' => 30],
            ['nama' => 'Mie Ayam',        'kategori' => 'makanan', 'harga' => 10000, 'stok' => 30],
            ['nama' => 'Ayam Geprek',     'kategori' => 'makanan', 'harga' => 16000, 'stok' => 25],
            ['nama' => 'Nasi Ayam Bakar', 'kategori' => 'makanan', 'harga' => 18000, 'stok' => 20],
            ['nama' => 'Es Teh',          'kategori' => 'minuman', 'harga' => 3000,  'stok' => 50],
            ['nama' => 'Es Jeruk',        'kategori' => 'minuman', 'harga' => 6000,  'stok' => 50],
            ['nama' => 'Kopi Susu',       'kategori' => 'minuman', 'harga' => 7000,  'stok' => 40],
        ];

        foreach ($menus as $menu) {
            Menu::firstOrCreate(['nama' => $menu['nama']], $menu);
        }

        CanteenStatus::firstOrCreate([], ['status' => 'tidak_penuh']);
    }
}
