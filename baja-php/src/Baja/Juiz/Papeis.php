<?php
declare(strict_types=1);

namespace Baja\Juiz;

use Baja\Rbac\Delegation\GrantRefused;
use Baja\Rbac\Delegation\RoleGranting;

/**
 * Words for juiz/admin_usuario.php, the stopgap page that gives and takes
 * roles (BAJAAPP-76).
 */
final class Papeis
{
    /**
     * Why RoleGranting said no, for the person who asked: always in
     * Portuguese, never the core's (English) message.
     */
    public static function recusa(GrantRefused $refused): string
    {
        return match ($refused->reason) {
            GrantRefused::NO_ROLE_GRANT => 'Você não pode dar ou tirar papéis nesse lugar.',
            GrantRefused::ESCALATION => 'Esse papel inclui permissões que você mesmo não tem nesse lugar.',
            GrantRefused::SYSTEM_ROLE => 'Esse papel é de sistema: só quem edita papéis pode dá-lo ou tirá-lo.',
            GrantRefused::ROLE_NOT_ALLOWED_HERE => 'Esse papel não pode ser dado nesse tipo de lugar.',
            GrantRefused::UNKNOWN_NODE => 'Esse lugar não existe.',
            GrantRefused::UNKNOWN_ROLE, GrantRefused::INVALID_ROLE => 'Esse papel não existe.',
            GrantRefused::UNKNOWN_USER => 'Esse usuário não existe.',
            GrantRefused::NO_FORUM_ACCOUNT => 'Esse usuário não está ligado a uma conta do fórum. Peça a um administrador do servidor para ligar (scripts/vincular-contas.php).',
            GrantRefused::UNKNOWN_GRANT, GrantRefused::ALREADY_REVOKED => 'Esse papel já não está ativo.',
            GrantRefused::VALID_UNTIL_REQUIRED => 'O evento não tem data de término (data_fim): informe até quando, ou preencha a data em evento.php.',
            GrantRefused::VALID_UNTIL_IN_PAST => 'Já passou: escolha uma data.',
            GrantRefused::VALID_UNTIL_AFTER_GRANTER => $refused->limit === null
                ? 'A data de término é depois do fim do seu próprio acesso: escolha uma data anterior, ou deixe em branco.'
                : 'Você só pode dar papéis aqui até ' . FimDoPapel::quando($refused->limit) . ': escolha essa data ou uma anterior, ou deixe em branco.',
            GrantRefused::ROLE_NOT_FOR_THIS_PROVA => 'Esse papel só pode ser dado numa prova com contagem de voltas.',
            GrantRefused::NO_ROLE_MANAGE => 'Só quem edita papéis pode fazer isso.',
            GrantRefused::NO_PLACES => 'Marque pelo menos um lugar.',
            GrantRefused::TOO_MANY_PLACES => 'Lugares demais de uma vez: marque no máximo ' . RoleGranting::MAX_PLACES_AT_ONCE
                . '. Para tudo de um evento, marque o evento em vez de cada prova.',
            // The core's message is English and for the logs (GrantRefused):
            // a reason without words of its own gets a plain sentence.
            default => 'Não foi possível fazer isso.',
        };
    }
}
