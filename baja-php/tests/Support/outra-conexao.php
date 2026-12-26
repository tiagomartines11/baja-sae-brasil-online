<?php
declare(strict_types=1);

// The other process of OutraConexao. Two arguments: the SQL whose rows it holds, and the SQL it asks for later.
require dirname(__DIR__, 2) . '/vendor/autoload.php';

$pdo = Baja\Tests\Support\WritableTestDatabase::separatePdo();
$pdo->beginTransaction();
$pdo->exec($argv[1]);
echo "preso\n";
fgets(STDIN);
$pdo->exec($argv[2]);
echo "conseguiu\n";
fgets(STDIN);
$pdo->rollBack();
echo "largou\n";
