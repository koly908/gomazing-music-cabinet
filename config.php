<?php
declare(strict_types=1);

/**
 * GOMAZING Music Cabinet — настройки.
 * ВНИМАНИЕ: перед запуском впиши пароль от БД в 'pass' (в открытый репозиторий его не кладут).
 * Сайту НЕ нужен свой домен для файлов: mp3 уходят на pomf2.lain.la.
 */
return [
    'db' => [
        'host'    => '80.242.59.112',
        'port'    => 3306,
        'user'    => 'gs374769',
        'pass'    => 'ВПИШИ_ПАРОЛЬ_ОТ_БД',
        'name'    => 'gs374769',
        'charset' => 'utf8mb4',
    ],

    'max_file_bytes'        => 25 * 1024 * 1024,
    'max_tracks_per_account' => 20,
    'max_playlist'          => 20,
];
