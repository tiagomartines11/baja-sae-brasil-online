<?php
declare(strict_types=1);

namespace Robos;

/**
 * May the robots run here? Only on staging and on the test stack.
 *
 * It looks at several things that do not depend on each other, and ALL of
 * them must be right. One wrong line in a .env is then not enough to let
 * robots into production. What it cannot find out counts as wrong.
 *
 * This class only judges. Ambiente is who goes and looks, so every refusal
 * can be tested without a server.
 */
final class Guarda
{
    /**
     * marker => the only domain, ENV and nginx modes it goes with.
     *
     * Staging says ENV=prod, like production, and must: with any other value
     * bootstrap.php shows PHP's errors on the pages. So ENV does not tell the
     * two apart. What does: production is bajasaebrasil.net, with listen-tls,
     * a forum of its own domain and a real mail server.
     */
    private const LUGARES = [
        'staging' => ['dominio' => 'bajasaebrasil.com.br', 'env' => 'prod', 'modos' => ['listen-proxied']],
        'teste' => ['dominio' => 'baja.local', 'env' => 'dev', 'modos' => ['listen-http', 'listen-proxied']],
    ];

    /**
     * @param array<string, mixed> $fatos Ambiente::fatos()
     * @return list<string> why not, in Portuguese; empty when they may run
     */
    public static function motivosParaRecusar(array $fatos): array
    {
        $lugar = self::LUGARES[$fatos['marca'] ?? ''] ?? null;
        if ($lugar === null) {
            // Without the marker the other answers mean nothing.
            return ['Este servidor não tem a marca ROBOS_PERMITIDOS (staging ou teste). Só o staging e a pilha de teste têm.'];
        }
        $dominio = $lugar['dominio'];
        $permitidos = array_filter(array_map('trim', explode(',', strtolower((string) ($fatos['emails_permitidos'] ?? '')))));
        $recusas = [
            "O domínio não é $dominio, o único que combina com a marca." => ($fatos['dominio'] ?? null) !== $dominio,
            "ENV está vazio ou não é {$lugar['env']}, o único que combina com a marca." => ($fatos['env'] ?? null) !== $lugar['env'],
            'O modo do nginx (LISTEN_MODE) não é o deste ambiente.' => !in_array($fatos['modo'] ?? null, $lugar['modos'], true),
            "O fórum não está configurado para $dominio (cookie_domain)." => ltrim((string) ($fatos['forum_cookie'] ?? ''), '.') !== $dominio,
            'Os e-mails do sistema não vão para o Mailpit (SMTP_HOST).' => ($fatos['smtp'] ?? null) !== 'mailpit',
            'Quem responde no endereço do Mailpit não é o Mailpit, ou ele está desligado.' => ($fatos['mailpit_responde'] ?? null) !== true,
            'O Mailpit repassa mensagens para outro servidor.' => ($fatos['mailpit_repassa'] ?? null) !== false,
            'Os e-mails do fórum não vão para o Mailpit.' => ($fatos['forum_email'] ?? null) !== 'mailpit' && ($fatos['forum_email'] ?? null) !== 'desligado',
            'VOLUNTARIO_EMAIL_PERMITIDOS está vazio: qualquer pessoa poderia receber e-mail.' => $permitidos === [],
            'VOLUNTARIO_EMAIL_PERMITIDOS não tem ' . Robo::DOMINIO . ': os e-mails dos robôs ficariam bloqueados.' => $permitidos !== [] && !in_array(Robo::DOMINIO, $permitidos, true),
        ];
        return array_keys(array_filter($recusas));
    }
}
