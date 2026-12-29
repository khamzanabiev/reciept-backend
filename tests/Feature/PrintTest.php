<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PrintTest extends TestCase
{
    use RefreshDatabase;

    private function token(): string
    {
        $this->seed(DatabaseSeeder::class);

        return $this->postJson('/api/auth/pin', ['pin' => '9999'])->json('token');
    }

    private function document(): array
    {
        return [
            'id' => 1, 'orderId' => 1, 'orderNumber' => 7, 'kind' => 'receipt', 'title' => 'Чек', 'at' => '2026-12-29T06:00:00.000Z',
            'by' => 5, 'byName' => 'Владелец', 'amount' => 37.4, 'packageNo' => null, 'seat' => null, 'tax' => 3.4, 'place' => 'Стол 5',
            'lines' => [['id' => 1, 'name' => 'Оливье', 'price' => 17, 'qty' => 2, 'deleted' => false]],
            'payments' => [['payTypeId' => 1, 'amount' => 37.4]],
        ];
    }

    public function test_document_is_sent_to_the_printer_address(): void
    {
        $token = $this->token();
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);
        $this->withToken($token)->patchJson('/api/refs/printers/1', ['address' => '127.0.0.1:'.$port])->assertOk();

        $this->withToken($token)->postJson('/api/printers/1/print', ['document' => $this->document()])
            ->assertOk()
            ->assertJson(['printerId' => 1, 'printerName' => 'Главная касса']);

        $client = stream_socket_accept($server, 1);
        $printed = mb_convert_encoding(stream_get_contents($client), 'UTF-8', 'CP866');
        $this->assertStringContainsString('Оливье', $printed);
        $this->assertStringContainsString('2 x 17.00 = 34.00', $printed);
        $this->assertStringContainsString('ИТОГО: 37.40', $printed);
        $this->assertStringContainsString('Наличные: 37.40', $printed);
    }

    public function test_unreachable_printer_answers_503_so_the_next_one_is_tried(): void
    {
        $token = $this->token();
        config(['printer.timeout' => 1]);
        $this->withToken($token)->patchJson('/api/refs/printers/1', ['address' => '127.0.0.1:1'])->assertOk();

        $this->withToken($token)->postJson('/api/printers/1/print', ['document' => $this->document()])
            ->assertStatus(503)
            ->assertJson(['message' => 'Принтер «Главная касса» не отвечает']);
    }
}
