<?php

declare(strict_types=1);

namespace App\Services;

use App\DTO\ReceiptData;
use Mike42\Escpos\PrintConnectors\NetworkPrintConnector;
use Mike42\Escpos\Printer;
use RuntimeException;
use Throwable;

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
            $printer->text($receipt->title."\n");
            $printer->setEmphasis(false);

            $printer->text("ЧЕК № {$receipt->receiptNumber}\n");
            $printer->text(str_repeat('-', config('printer.width'))."\n");

            $printer->setJustification(Printer::JUSTIFY_LEFT);

            foreach ($receipt->items as $item) {
                $printer->text($item['name']."\n");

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

            $printer->text(str_repeat('-', config('printer.width'))."\n");

            $printer->setEmphasis(true);
            $printer->text(
                'ИТОГО: '.number_format($receipt->total, 2, '.', '')."\n"
            );
            $printer->setEmphasis(false);

            $printer->feed(3);
            $printer->cut();
        } catch (Throwable $e) {
            throw new RuntimeException(
                'Ошибка печати чека: '.$e->getMessage(),
                previous: $e
            );
        } finally {
            if ($printer !== null) {
                $printer->close();
            }
        }
    }

    /**
     * Print an order document (receipt, precheck, refund, void, kitchen ticket)
     * on the network printer at the given host and port.
     *
     * @param  array<string, mixed>  $document
     * @param  array<int, array{name: string, amount: float}>  $payments
     */
    public function printDocument(array $document, array $payments, string $host, int $port): void
    {
        $printer = null;
        $width = (int) config('printer.width');

        try {
            $printer = new Printer(new NetworkPrintConnector($host, $port, (int) config('printer.timeout')));
            $printer->initialize();

            $printer->setJustification(Printer::JUSTIFY_CENTER);
            $printer->setEmphasis(true);
            $printer->text($document['title']."\n");
            $printer->setEmphasis(false);
            $printer->text('Заказ № '.$document['orderNumber'].(empty($document['place']) ? '' : ', '.$document['place'])."\n");
            $printer->text(date('d.m.Y H:i', strtotime((string) $document['at'])).(empty($document['byName']) ? '' : ', '.$document['byName'])."\n");
            $printer->text(str_repeat('-', $width)."\n");

            $printer->setJustification(Printer::JUSTIFY_LEFT);
            foreach ($document['lines'] ?? [] as $line) {
                if (! empty($line['deleted'])) {
                    continue;
                }
                $printer->text($line['name']."\n");
                $printer->text(sprintf("  %s x %s = %s\n", $line['qty'], self::money($line['price']), self::money($line['qty'] * $line['price'])));
            }
            $printer->text(str_repeat('-', $width)."\n");

            if (! empty($document['tax'])) {
                $printer->text('Налог: '.self::money($document['tax'])."\n");
            }
            $printer->setEmphasis(true);
            $printer->text('ИТОГО: '.self::money($document['amount'] ?? 0)."\n");
            $printer->setEmphasis(false);
            foreach ($payments as $payment) {
                $printer->text($payment['name'].': '.self::money($payment['amount'])."\n");
            }

            $printer->feed(3);
            $printer->cut();
        } catch (Throwable $e) {
            throw new RuntimeException('Ошибка печати документа: '.$e->getMessage(), previous: $e);
        } finally {
            $printer?->close();
        }
    }

    private static function money(mixed $value): string
    {
        return number_format((float) $value, 2, '.', '');
    }
}
