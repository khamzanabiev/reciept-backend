<?php

namespace Database\Seeders;

use App\Models\User;
use App\Services\Pos\PosSeed;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the employees and the restaurant data: menu, halls, references, warehouse.
     * Rights stay empty so every employee follows the rights of the role.
     */
    public function run(): void
    {
        $employees = [
            ['name' => 'Анна', 'pin' => '1111', 'role' => 'waiter', 'station' => null],
            ['name' => 'Тимур', 'pin' => '1212', 'role' => 'waiter', 'station' => null],
            ['name' => 'Кассир', 'pin' => '2222', 'role' => 'cashier', 'station' => null],
            ['name' => 'Менеджер', 'pin' => '3333', 'role' => 'manager', 'station' => null],
            ['name' => 'Владелец', 'pin' => '9999', 'role' => 'owner', 'station' => null],
            ['name' => 'Повар', 'pin' => '5555', 'role' => 'cook', 'station' => null],
            ['name' => 'Кладовщик', 'pin' => '4444', 'role' => 'storekeeper', 'station' => null],
            ['name' => 'Курьер Максим', 'pin' => '7777', 'role' => 'courier', 'station' => null],
            ['name' => 'Курьер Олег', 'pin' => '8888', 'role' => 'courier', 'station' => null],
            ['name' => 'Повар горячего цеха', 'pin' => '5557', 'role' => 'cook', 'station' => 1],
            ['name' => 'Повар холодного цеха', 'pin' => '5556', 'role' => 'cook', 'station' => 2],
            ['name' => 'Бармен', 'pin' => '6666', 'role' => 'cook', 'station' => 3],
        ];

        foreach ($employees as $employee) {
            User::updateOrCreate(
                ['email' => $employee['pin'].'@r-checker.local'],
                [
                    'name' => $employee['name'], 'password' => Hash::make($employee['pin']),
                    'pin' => $employee['pin'], 'role' => $employee['role'], 'rights' => null,
                    'station_id' => $employee['station'], 'active' => true,
                ]
            );
        }

        app(PosSeed::class)->reset();
    }
}
