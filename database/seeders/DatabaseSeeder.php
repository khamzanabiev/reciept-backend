<?php

namespace Database\Seeders;

use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        // User::factory(10)->create();

        User::factory()->create([
            'name' => 'Test User',
            'email' => 'test@example.com',
        ]);

        $employees = [
            ['name' => 'Анна', 'pin' => '1111', 'role' => 'waiter', 'rights' => ['order.create', 'line.delete', 'precheck.print']],
            ['name' => 'Кассир', 'pin' => '2222', 'role' => 'cashier', 'rights' => ['pay', 'order.void', 'precheck.print']],
            ['name' => 'Менеджер', 'pin' => '3333', 'role' => 'manager', 'rights' => ['order.create', 'order.any', 'line.delete', 'precheck.print', 'precheck.cancel', 'pay', 'kitchen', 'reports', 'shift.manage', 'discount.apply', 'markup.apply', 'order.split', 'order.move', 'order.void', 'refs.edit']],
            ['name' => 'Владелец', 'pin' => '9999', 'role' => 'owner', 'rights' => ['order.create', 'order.any', 'pay', 'kitchen', 'reports', 'shift.manage', 'shift.closeGeneral', 'shift.closeCash', 'discount.apply', 'markup.apply', 'order.split', 'order.move', 'order.void', 'refs.edit', 'warehouse.view', 'warehouse.edit', 'delivery.manage']],
        ];

        foreach ($employees as $employee) {
            User::updateOrCreate(
                ['email' => $employee['pin'].'@r-checker.local'],
                [
                    'name' => $employee['name'], 'password' => Hash::make($employee['pin']),
                    'pin' => $employee['pin'], 'role' => $employee['role'], 'rights' => $employee['rights'],
                    'station_id' => null, 'active' => true,
                ]
            );
        }
    }
}
