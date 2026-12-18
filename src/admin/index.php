<?php
declare(strict_types=1);
// Админка (Sveltia) — только после входа.
require __DIR__ . '/_inc/lib.php';
dm_gate('index.html');
