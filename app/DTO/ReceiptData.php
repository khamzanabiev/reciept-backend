<?php

declare(strict_types=1);

namespace App\DTO;

final readonly class ReceiptData
{
    public function __construct(
        public string $receiptNumber,
        public string $title,
        public array $items,
        public float $total,
    ) {}

    public static function fromArray(array $data): self
    {
        return new self(
            receiptNumber: $data['receipt_number'],
            title: $data['title'],
            items: $data['items'],
            total: (float) $data['total'],
        );
    }
}