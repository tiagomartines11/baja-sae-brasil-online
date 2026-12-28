<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Rbac\Clock;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Baja\Voluntario\Formulario\Cifra;
use Baja\Voluntario\Formulario\ValoresConhecidos;
use DateTimeImmutable;

/**
 * "Guardar para o próximo evento" (BAJAAPP-119): the person's last answer to
 * a sensitive question (diet), kept only because they ticked that choice.
 *
 * It is a copy of its own, encrypted, apart from the event's answers. Nobody
 * but the person ever gets it: HR and the kitchen only see what was sent for
 * their event. At the next event it fills in the person's own page, and
 * counts for nothing until they send it.
 *
 * It goes away when they answer again (replaced, or deleted if they do not
 * tick), when they delete it or take their consent back, and after the
 * longest period, "sigilosas_guardadas" of Retencao. While SAE has not set
 * that period, nothing is kept, and the choice is not offered.
 *
 * Like the answers, it is not in the nightly backup.
 */
final class SigilosasGuardadas
{
    public const RETENCAO = 'sigilosas_guardadas';

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private Registro $registro)
    {
    }

    /** Is the choice offered? Only once SAE has set the longest period. */
    public function oferece(): bool
    {
        return $this->desde() !== null;
    }

    /** Is anything kept? Not what. */
    public function tem(int $pessoaId): bool
    {
        $registros = $this->pessoas->registros($pessoaId);
        return $this->banco->valor('SELECT 1 FROM voluntario_sigilosa_guardada WHERE pessoa_id IN (' . Banco::marcas($registros) . ') LIMIT 1', $registros) !== null;
    }

    /** The person changed their mind. What they answered for an event stays with that event. */
    public function apagar(int $pessoaId): void
    {
        $registros = $this->pessoas->registros($pessoaId);
        $this->registro->pessoa($pessoaId, Quem::pessoa(), fn() => $this->banco->executar('DELETE FROM voluntario_sigilosa_guardada WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros));
    }

    /**
     * The person answered. What was kept of these questions goes away, and
     * the new answer takes its place only when they ticked the choice.
     *
     * @param list<array<string, mixed>> $perguntas
     * @param array<string, mixed>       $respostas from Respostas::conferir()
     */
    public function trocar(int $pessoaId, string $programaId, array $perguntas, #[\SensitiveParameter] array $respostas, bool $guardar): void
    {
        $sensiveis = array_filter($perguntas, static fn(array $p) => $p['sensivel']);
        if ($sensiveis === []) {
            return;
        }
        $registros = $this->pessoas->registros($pessoaId);
        $this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($registros, $programaId, $sensiveis, $respostas, $guardar): void {
            $codigos = array_column($sensiveis, 'codigo');
            $this->banco->executar(
                'DELETE FROM voluntario_sigilosa_guardada WHERE programa_id = ? AND pessoa_id IN (' . Banco::marcas($registros) . ') AND pergunta_codigo IN (' . Banco::marcas($codigos) . ')',
                [$programaId, ...$registros, ...$codigos]
            );
            foreach ($guardar && $this->oferece() ? $sensiveis : [] as $p) {
                if (($respostas[$p['codigo']] ?? null) !== null) {
                    $this->banco->inserir('voluntario_sigilosa_guardada', [
                        'pessoa_id' => $registros[0], 'programa_id' => $programaId, 'pergunta_codigo' => $p['codigo'], 'texto_id' => $p['texto']['texto_id'],
                        'valor_cifrado' => Cifra::fechar(['guardada', $registros[0], $programaId, $p['codigo']], $respostas[$p['codigo']]), 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s'),
                    ]);
                }
            }
        });
    }

    /**
     * For the person's own page, in the format Respostas takes as "valor".
     * An answer with an option that no longer exists is left out whole.
     *
     * @param list<array<string, mixed>> $perguntas
     * @return array<string, mixed> by question code
     */
    public function daPropriaPessoa(int $pessoaId, string $programaId, array $perguntas): array
    {
        $desde = $this->desde();
        if ($desde === null) {
            return [];
        }
        $guardadas = array_column(array_filter($this->linhas($pessoaId, $desde), static fn(array $l) => $l['programa_id'] === $programaId), null, 'pergunta_codigo');
        $valores = [];
        foreach ($perguntas as $p) {
            $l = $p['sensivel'] ? $guardadas[$p['codigo']] ?? null : null;
            if ($l !== null) {
                $valor = ValoresConhecidos::inteira($p, self::abrir($l));
                $valores += $valor === null ? [] : [$p['codigo'] => $valor];
            }
        }
        return $valores;
    }

    /**
     * What is kept, in words, for the person to see it on their own page, and
     * apagar() if they want.
     *
     * @return list<array{programa_id: string, pergunta: string, resposta: string, guardada_em: string, apaga_em: string}>
     */
    public function mostrar(int $pessoaId): array
    {
        $dias = $this->dias();
        return $dias === null ? [] : array_map(
            fn(array $l) => $this->mostrada($l) + ['apaga_em' => (new DateTimeImmutable($l['criado_em']))->modify("+$dias days")->format('Y-m-d H:i:s')],
            $this->linhas($pessoaId, (string) $this->desde())
        );
    }

    /**
     * Everything still in the table, also what is past its period and waits
     * for the daily command. For the copy of a person's data, which must say
     * what we have and not what we should have.
     *
     * @return list<array{programa_id: string, pergunta: string, resposta: string, guardada_em: string}>
     */
    public function todas(int $pessoaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        return array_map($this->mostrada(...), $this->banco->linhas('SELECT * FROM voluntario_sigilosa_guardada WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY criado_em, pessoa_id, pergunta_codigo', $registros));
    }

    /** @return array{programa_id: string, pergunta: string, resposta: string, guardada_em: string} */
    private function mostrada(array $l): array
    {
        return [
            'programa_id' => $l['programa_id'],
            'pergunta' => (string) $this->banco->valor(
                'SELECT p.enunciado FROM voluntario_pergunta p JOIN voluntario_formulario_versao v USING (versao_id) JOIN voluntario_formulario f USING (formulario_id)
                 WHERE p.codigo = ? AND p.sensivel = 1 AND f.programa_id = ? ORDER BY p.pergunta_id DESC LIMIT 1',
                [$l['pergunta_codigo'], $l['programa_id']]
            ),
            'resposta' => self::emPalavras(self::abrir($l)),
            'guardada_em' => $l['criado_em'],
        ];
    }

    /** The consent was taken back: under any version of that text. */
    public function semConsentimento(array $pessoaIds, int $textoId): void
    {
        $this->registro->pessoa((int) $pessoaIds[0], Quem::pessoa(), fn() => $this->banco->executar(
            'DELETE g FROM voluntario_sigilosa_guardada g JOIN voluntario_texto t USING (texto_id) JOIN voluntario_texto r ON r.programa_id = t.programa_id AND r.codigo = t.codigo
             WHERE r.texto_id = ? AND g.pessoa_id IN (' . Banco::marcas($pessoaIds) . ')',
            [$textoId, ...$pessoaIds]
        ));
    }

    /** What was kept before this moment is too old, also if the daily command has not deleted it yet. Null: no period. */
    private function desde(): ?string
    {
        $dias = $this->dias();
        return $dias === null ? null : $this->relogio->now()->modify("-$dias days")->format('Y-m-d H:i:s');
    }

    private function dias(): ?int
    {
        $dias = $this->banco->valor('SELECT dias FROM voluntario_retencao WHERE tipo = ?', [self::RETENCAO]);
        return $dias === null ? null : (int) $dias;
    }

    /** One row for each question of each program. Two joined records may each have one: the newest counts. */
    private function linhas(int $pessoaId, string $desde): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $linhas = [];
        foreach ($this->banco->linhas('SELECT * FROM voluntario_sigilosa_guardada WHERE criado_em >= ? AND pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY criado_em, pessoa_id', [$desde, ...$registros]) as $l) {
            $linhas["{$l['programa_id']}/{$l['pergunta_codigo']}"] = $l;
        }
        return array_values($linhas);
    }

    private static function abrir(array $l): mixed
    {
        return Cifra::abrir(['guardada', (int) $l['pessoa_id'], $l['programa_id'], $l['pergunta_codigo']], $l['valor_cifrado']);
    }

    private static function emPalavras(#[\SensitiveParameter] mixed $valor): string
    {
        return match (true) {
            is_bool($valor) => $valor ? 'Sim' : 'Não',
            is_array($valor) => implode(', ', array_column(isset($valor['codigo']) ? [$valor] : $valor, 'rotulo')),
            default => (string) $valor,
        };
    }
}
