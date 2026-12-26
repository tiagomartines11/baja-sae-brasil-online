<?php
/**
 * Every request to app.<domain>/api/app/... arrives here (see
 * baja-infra/nginx/templates/baja-web.conf.template). The endpoints are
 * listed in Baja\Api\App\Endpoints; docs/app-api.md explains the rules.
 *
 * In a folder of its own, and not in api/, because that one is the root of
 * the public api. host, where nothing with a session may be reachable.
 */
declare(strict_types=1);

use Baja\Api\App\Dispatcher;
use Baja\Api\App\Endpoints;

(new Dispatcher(Endpoints::all()))->serve();
