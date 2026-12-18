<?php
declare(strict_types=1);
// Выход из админки.
require __DIR__ . '/_inc/lib.php';

dm_session();
if (!empty($_SESSION['u']['login'])) {
    dm_log('выход');
}
dm_logout();
dm_redirect('login.php');
