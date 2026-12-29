<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Restaurant timezone
    |--------------------------------------------------------------------------
    |
    | Reports group sales by local day and hour, and the courier screen shows
    | "today". Those boundaries follow the restaurant clock, not UTC.
    |
    */

    'timezone' => env('POS_TIMEZONE', 'Asia/Dushanbe'),

    /*
    |--------------------------------------------------------------------------
    | Cash register station
    |--------------------------------------------------------------------------
    */

    'cash_station' => env('POS_CASH_STATION', 'Касса 1'),

    /*
    |--------------------------------------------------------------------------
    | Seed data
    |--------------------------------------------------------------------------
    |
    | Menu, halls, references and warehouse data loaded into an empty database.
    |
    */

    'seed_file' => database_path('data/pos-seed.json'),

];
