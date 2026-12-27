<?php
declare(strict_types=1);

/**
 * The test endpoints behind PHP's own small web server, for
 * tests/Unit/Api/App/NeverHtmlTest.php, which starts it. The person is made
 * up: a forum account without a row in `user`. No database, no Redis.
 */

use Baja\Api\App\Caller;
use Baja\Api\App\Dispatcher;
use Baja\Api\App\Limits;
use Baja\Tests\Support\AppTestEndpoints;

if (PHP_SAPI !== 'cli-server') {
    exit; // never through a real web server
}
require dirname(__DIR__, 2) . '/vendor/autoload.php';

(new Dispatcher(
    AppTestEndpoints::all(),
    static fn(): Caller => new Caller(9001, 'pessoa_de_teste', null),
    new Limits(static fn(): array => ['allowed' => true, 'reset' => 0])
))->serve();
