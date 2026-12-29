<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ApiFeatureTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A basic feature test example.
     */
    public function test_example(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_pin_login_and_menu(): void
    {
        $this->seed(DatabaseSeeder::class);

        $login = $this->postJson('/api/auth/pin', ['pin' => '1111']);
        $login->assertOk()->assertJsonPath('employee.role', 'waiter');

        $token = $login->json('token');
        $this->withToken($token)->getJson('/api/menu')
            ->assertOk()
            ->assertJsonStructure(['categories', 'dishes', 'modifierGroups']);
    }

    public function test_invalid_pin(): void
    {
        $this->postJson('/api/auth/pin', ['pin' => '0000'])
            ->assertUnauthorized()
            ->assertJson(['message' => 'Неверный PIN']);
    }

    public function test_create_order_and_add_line(): void
    {
        $this->seed(DatabaseSeeder::class);
        $login = $this->postJson('/api/auth/pin', ['pin' => '1111']);
        $token = $login->json('token');

        $order = $this->withToken($token)->postJson('/api/orders', [
            'tableId' => 5,
            'guests' => 2,
        ]);
        $order->assertCreated()->assertJsonPath('tableId', 5);

        $orderId = $order->json('id');
        $dish = collect($this->withToken($token)->getJson('/api/menu')->json('dishes'))
            ->first(fn (array $dish): bool => empty($dish['variants']));
        $expected = round($dish['price'] * 2 * 1.1, 2);
        $line = $this->withToken($token)->postJson('/api/orders/'.$orderId.'/lines', [
            'dishId' => $dish['id'],
            'qty' => 2,
        ])->assertOk();
        $this->assertEqualsWithDelta($expected, $line->json('total'), 0.001);
        $this->assertNull($line->json('lines.0.packageNo'));
    }
}
