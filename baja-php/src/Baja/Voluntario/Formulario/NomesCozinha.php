<?php
declare(strict_types=1);

namespace Baja\Voluntario\Formulario;

use Baja\Pessoa\Banco;

/**
 * The names HR gave, for the kitchen, to what somebody wrote about food
 * (table voluntario_cozinha_nome, BAJAAPP-119). Only keeps them: who may see
 * and choose them is in Voluntario\Cozinha.
 *
 * A name says what the person cannot eat, so it is treated as the answer
 * itself: encrypted, not in the nightly backup, and gone with it. MySQL
 * deletes it together with the answer (foreign key), whoever deletes that.
 */
final class NomesCozinha
{
    public function __construct(private Banco $banco)
    {
    }

    /**
     * @param int[] $envioIds
     * @return array<int, array<int, list<string>>> form => question => the names. One without a name yet is not here
     */
    public function ler(array $envioIds): array
    {
        $nomes = [];
        foreach ($envioIds === [] ? [] : $this->banco->linhas('SELECT envio_id, pergunta_id, nomes_cifrados FROM voluntario_cozinha_nome WHERE envio_id IN (' . Banco::marcas($envioIds) . ')', array_values($envioIds)) as $l) {
            $nomes[(int) $l['envio_id']][(int) $l['pergunta_id']] = Cifra::abrir(self::dono((int) $l['envio_id'], (int) $l['pergunta_id']), $l['nomes_cifrados']);
        }
        return $nomes;
    }

    /** @param list<string> $nomes */
    public function guardar(int $envioId, int $perguntaId, #[\SensitiveParameter] array $nomes, ?int $autorId, string $em): void
    {
        $this->apagar($envioId, $perguntaId);
        $this->banco->inserir('voluntario_cozinha_nome', [
            'envio_id' => $envioId, 'pergunta_id' => $perguntaId, 'nomes_cifrados' => Cifra::fechar(self::dono($envioId, $perguntaId), $nomes), 'autor_id' => $autorId, 'criado_em' => $em,
        ]);
    }

    public function apagar(int $envioId, int $perguntaId): void
    {
        $this->banco->executar('DELETE FROM voluntario_cozinha_nome WHERE envio_id = ? AND pergunta_id = ?', [$envioId, $perguntaId]);
    }

    /** The word makes it another text than the answer's, so that neither opens in the place of the other. */
    private static function dono(int $envioId, int $perguntaId): array
    {
        return ['cozinha', $envioId, $perguntaId];
    }
}
