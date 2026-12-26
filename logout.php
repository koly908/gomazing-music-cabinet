<?php
declare(strict_types=1);
define('GMZ_CABINET', true);
require __DIR__ . '/lib.php';
gmz_logout();
header('Location: ./');
exit;
