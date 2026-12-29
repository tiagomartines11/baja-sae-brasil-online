<?php
namespace Baja\Juiz;

use Baja\Rbac\Authorization;
use Baja\Url;

// The cars of an event are in the app (docs/equipes.md), which asks for the
// login and checks the permission itself. equipe.php arrives here too: ?id=12
// was one car, and ?nova=true one more.
$carro = isset($_GET['nova']) ? 'novo' : ($_GET['id'] ?? null);
$pagina = ['evt' => Authorization::currentEventId()]
    + (is_string($carro) && preg_match('/^(novo|[0-9]{1,6})$/D', $carro) === 1 ? ['carro' => $carro] : []);
header('Cache-Control: private, no-store');
header('Location: ' . Url::subdomain('app', '/gestao/carros?' . http_build_query($pagina)), true, 302);
exit;
