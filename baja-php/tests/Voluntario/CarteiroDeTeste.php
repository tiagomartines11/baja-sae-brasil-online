<?php
declare(strict_types=1);

namespace Baja\Tests\Voluntario;

use Baja\Util\Entrega;
use Baja\Voluntario\Email\Carteiro;

/** Sends nothing: keeps every e-mail in a list, and answers what the test told it to. */
final class CarteiroDeTeste implements Carteiro
{
    /** @var list<array{para: string, assunto: string, corpo: string, remetente: array}> */
    public array $enviados = [];
    /** @var Entrega[] the answers to the next e-mails; after the last one, everything is accepted */
    public array $respostas = [];
    /** @var callable|null runs in the middle of a delivery */
    public $durante = null;

    public function entregar(string $para, string $assunto, string $corpo, array $remetente): Entrega
    {
        $this->enviados[] = compact('para', 'assunto', 'corpo', 'remetente');
        if ($this->durante !== null) {
            ($this->durante)();
        }
        return array_shift($this->respostas) ?? Entrega::ACEITA;
    }

    /** The secret in the last e-mail's link to this page. */
    public function segredo(string $pagina = '/voluntarios/entrar'): string
    {
        preg_match('~' . preg_quote($pagina, '~') . '#([A-Za-z0-9_-]+)~', end($this->enviados)['corpo'], $p);
        return $p[1] ?? '';
    }
}
