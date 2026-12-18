<?php
declare(strict_types=1);
// Журнал правок и откат — только владельцу.
require __DIR__ . '/_inc/lib.php';
dm_gate('zhurnal.html', true);
