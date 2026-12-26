<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Recusado;

/**
 * Saving a form as the person types, on any of their devices (BAJAAPP-119).
 * For the registration and for the sign-up.
 *
 * WHAT NEVER GOES BACK TO THE PAGE: a CPF, and a sensitive answer. The page
 * only gets the codes of the ones that are saved ("guardadas"), and sends
 * {"manter": true} to keep them. A blank instead means blank.
 *
 * TWO DEVICES. Every save has a number (envio_id), and every save says which
 * one it started from. If there is a newer one, it is refused: the phone
 * must not silently undo what was typed on the computer.
 */
final class Rascunhos
{
    public function __construct(private Envios $envios)
    {
    }

    /**
     * For the page to start from.
     *
     * @param array<string, mixed>|null  $envio     the last form saved or sent, Envios::ultimo()
     * @param list<array<string, mixed>> $perguntas
     * @return array{salvo: array{envio_id: int, estado: string, em: string}|null, guardadas: string[]}
     */
    public function tela(?array $envio, array $perguntas): array
    {
        return [
            'salvo' => $envio === null ? null : ['envio_id' => (int) $envio['envio_id'], 'estado' => $envio['estado'], 'em' => $envio['criado_em']],
            'guardadas' => array_keys($this->guardadas($envio, $perguntas)),
        ];
    }

    /**
     * Puts the saved value where the page sent {"manter": true}; blank when
     * there is none.
     *
     * @param array<string, mixed> $entrada see Respostas
     */
    public function completar(?array $envio, array $perguntas, #[\SensitiveParameter] array $entrada): array
    {
        $manter = array_keys(array_filter($entrada, static fn(mixed $v) => $v === ['manter' => true]));
        $guardadas = $manter === [] ? [] : $this->guardadas($envio, $perguntas);
        foreach (array_intersect($manter, array_column(array_filter($perguntas, self::escondida(...)), 'codigo')) as $codigo) {
            $entrada[$codigo] = $guardadas[$codigo] ?? null;
        }
        return $entrada;
    }

    /**
     * Inside a transaction, with the person locked. What is wrong is left out
     * and named, and the rest is saved.
     *
     * @param int|null $anterior the envio_id the page started from; null when there was none
     * @return array{envio_id: int, em: string, erros: array<string, string>}
     * @throws Recusado DESATUALIZADO
     */
    public function salvar(Dono $dono, int $versaoId, array $perguntas, #[\SensitiveParameter] array $entrada, ?int $anterior): array
    {
        $envio = $this->envios->ultimo($dono, serveRascunho: true);
        if (($envio === null ? null : (int) $envio['envio_id']) !== $anterior) {
            throw new Recusado(Recusado::DESATUALIZADO, 'Há respostas mais novas, salvas em outro aparelho ou em outra aba. Recarregue a página para continuar de onde você parou.');
        }
        [$respostas, $erros] = Respostas::doRascunho($perguntas, $this->completar($envio, $perguntas, $entrada));
        if (!Cifra::disponivel()) {
            foreach (array_intersect(array_column(array_filter($perguntas, self::escondida(...)), 'codigo'), array_keys($respostas)) as $codigo) {
                unset($respostas[$codigo]);
                $erros[$codigo] = 'Não foi possível guardar esta resposta agora. O resto foi salvo.';
            }
        }
        $id = $this->envios->gravar($dono, $versaoId, $perguntas, $respostas, rascunho: true);
        return ['envio_id' => $id, 'em' => $this->envios->ultimo($dono, serveRascunho: true)['criado_em'], 'erros' => $erros];
    }

    /** @return array<string, mixed> by question code, as Respostas takes them */
    private function guardadas(?array $envio, array $perguntas): array
    {
        if ($envio === null || !Cifra::disponivel()) {
            return [];
        }
        $escondidas = $this->envios->escondidas((int) $envio['envio_id']);
        $guardadas = [];
        foreach (array_filter($perguntas, self::escondida(...)) as $p) {
            $e = $escondidas[$p['codigo']] ?? null;
            $valor = $e === null ? null : ValoresConhecidos::inteira($p, $e['valor']);
            // The consent was to another text: they have to be asked again.
            if ($valor !== null && (!$p['sensivel'] || $e['texto_id'] === $p['texto']['texto_id'])) {
                $guardadas[$p['codigo']] = $p['sensivel'] ? ['valor' => $valor, 'consentimento' => true] : $valor;
            }
        }
        return $guardadas;
    }

    private static function escondida(array $p): bool
    {
        return $p['sensivel'] || $p['fato'] === 'pessoa.cpf';
    }
}
