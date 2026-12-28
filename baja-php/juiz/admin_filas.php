<?php
namespace Baja\Juiz;

use Baja\Rbac\Authorization;
use Baja\Rbac\Permission\Permission;
use Baja\Url;

// The queues are in the app (docs/filas.md): who manages the event's queues
// arrives at their settings, anybody else at the list, where their own are.
// The app asks for the login and checks the permission itself.
$pagina = Authorization::currentUserCan(Permission::FILA_MANAGE, Authorization::currentEvent()) ? '/filas/configurar' : '/filas';
header('Cache-Control: private, no-store');
header('Location: ' . Url::subdomain('app', $pagina . '?' . http_build_query(['evt' => Authorization::currentEventId()])), true, 302);
exit;
