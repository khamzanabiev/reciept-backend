<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\ReceiptData;
use Mike42\Escpos\Printer;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Throwable;
use RuntimeException;

final class ReceiptPrinterService
{
    public function print(ReceiptData $receipt): void
    {
        $printer = null;

        try {
            $connector = new NetworkPrintConnector(
                config('printer.host'),
                config('printer.port'),
                config('printer.timeout')
            );

            $printer = new Printer($connector);

            $printer->initialize();

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setEmphasis(true);
            $printer->text($receipt->title . "\n");
            $printer->setEmphasis(false);

            $printer->text("ЧЕК № {$receipt->receiptNumber}\n");
            $printer->text(str_repeat('-', config('printer.width')) . "\n");

            $printer->setJustification(Printer::JUSTIFY_LEFT);

            foreach ($receipt->items as $item) {
                $printer->text($item['name'] . "\n");

                $printer->text(
                    sprintf(
                        "%s x %s = %s\n",
                        $item['quantity'],
                        number_format($item['price'], 2, '.', ''),
                        number_format(
                            $item['quantity'] * $item['price'],
                            2,
                            '.',
                            ''
                        )
                    )
                );
            }

            $printer->text(str_repeat('-', config('printer.width')) . "\n");

            $printer->setEmphasis(true);
            $printer->text(
                "ИТОГО: " . number_format($receipt->total, 2, '.', '') . "\n"
            );
            $printer->setEmphasis(false);

            $printer->feed(3);
            $printer->cut();
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Ошибка печати чека: ' . $e->getMessage(),
                previous: $e
            );
        } finally {
            if ($printer !== null) {
                $printer->close();
            }
        }
    }
}