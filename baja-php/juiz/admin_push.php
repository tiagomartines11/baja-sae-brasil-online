<?php
namespace Baja\Juiz;

use Baja\Rbac\Authorization;
use Baja\Url;

// Writing notifications is in the app (docs/notificacoes.md). It asks for the
// login and checks the permission itself.
header('Cache-Control: private, no-store');
header('Location: ' . Url::subdomain('app', '/notificacoes/enviar?' . http_build_query(['evt' => Authorization::currentEventId()])), true, 302);
exit;
