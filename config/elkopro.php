<?php

return [
    'enabled' => env('ELKOPRO_PRICE_ENABLED', false),
    'coefficient' => env('ELKOPRO_PRICE_COEF', 1.12),
    'ftp_host' => env('ELKOPRO_PRICE_FTP_HOST'),
    'ftp_user' => env('ELKOPRO_PRICE_FTP_USER'),
    'ftp_password' => env('ELKOPRO_PRICE_FTP_PASSWORD'),
];
