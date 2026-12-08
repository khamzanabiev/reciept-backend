<?php

return [
    'host' => env('PRINTER_HOST', '192.168.1.50'),
    'port' => (int) env('PRINTER_PORT', 9100),
    'timeout' => (int) env('PRINTER_TIMEOUT', 5),
    'width' => (int) env('PRINTER_WIDTH', 48),
];