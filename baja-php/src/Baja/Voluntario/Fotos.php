<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Arquivo\Armazens;
use Baja\Arquivo\FotoQuadrada;
use Baja\Arquivo\Vagas;
use Baja\Model\User;
use Baja\Perfil\Entrada;
use Baja\Pessoa\AcessoPessoa;
use Baja\Pessoa\Banco;
use Baja\Pessoa\Pessoas;
use Baja\Pessoa\Recusado;
use Baja\Rbac\Clock;
use Baja\Rbac\Permission\Permission;
use Baja\Registro\Quem;
use Baja\Registro\Registro;
use Throwable;

/**
 * The photo of a volunteer (BAJAAPP-141).
 *
 * WHO SEES IT. The person; HR; and people with a place in the same event,
 * once both results are published and until the event's last day. abrir()
 * checks it every time, and there is no other way to a photo.
 *
 * WHERE IT IS. The pictures are files in a store (Armazens), and the row in
 * pessoa_foto says which store and what they are called. The two cannot
 * change in the same instant, so the order is always the same:
 *
 *     a new photo       first the files, then the row
 *     deleting          first the row, then the files
 *
 * If the server stops in the middle, there is a file that no row points to.
 * Nobody can see it, and limpar() deletes it the next day. The other way
 * round there would be a row without its photo.
 *
 * A NEW PHOTO IS ANOTHER ONE, with another random code. The code is in the
 * address that the browser asks for, so a new photo is never confused with
 * the old one, and knowing a code opens nothing.
 */
final class Fotos
{
    /** The name of this content in the configuration: ARMAZEM_DE_FOTO_VOLUNTARIO. */
    public const CONTEUDO = 'foto_voluntario';
    public const CAMPO = FotoQuadrada::CAMPO;
    private const PASTA = 'fotos';
    private const MOTIVO = 500;
    /** The clean-up stops when it would delete more files than this, and more than one in ten. */
    private const ESTRANHO = 20;

    public function __construct(private Banco $banco, private Clock $relogio, private Pessoas $pessoas, private AcessoPessoa $acesso, private Armazens $armazens, private Registro $registro, private Vagas $vagas, private AvisoFoto $aviso)
    {
    }

    /**
     * For the person's own page.
     *
     * @return array{codigo: ?string, enviada_em: ?string, removida: array{em: string, motivo: string}|null, trocada: array{em: string, motivo: string}|null}
     *         codigo: for abrir(); null: no photo. removida: HR removed the last one, and they have not sent another.
     *         trocada: the one they have now was chosen by HR
     */
    public function ler(int $pessoaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $em = Banco::marcas($registros);
        $foto = $this->atual($registros);
        // The note about this very photo; without a photo, the one about its removal. "<=>" is "=" that also finds an empty one.
        $nota = $this->banco->linha(
            "SELECT criado_em AS em, motivo FROM pessoa_foto_remocao WHERE trocada_em IS NULL AND codigo_novo <=> ? AND pessoa_id IN ($em) ORDER BY remocao_id DESC LIMIT 1",
            [$foto['codigo'] ?? null, ...$registros]
        );
        return [
            'codigo' => $foto['codigo'] ?? null, 'enviada_em' => $foto['enviada_em'] ?? null,
            'removida' => $foto === null ? $nota : null, 'trocada' => $foto === null ? null : $nota,
        ];
    }

    /**
     * For a list: which of these people have a photo. It checks no permission:
     * the caller may already show these people. The photo itself is still
     * checked by abrir().
     *
     * @param int[] $pessoaIds
     * @return array<int, string> person => code; who has none is left out
     */
    public function codigos(array $pessoaIds): array
    {
        $codigos = [];
        foreach ($pessoaIds === [] ? [] : $this->banco->linhas(
            Pessoas::donoDe($pessoaIds) . ' SELECT d.raiz, f.codigo FROM pessoa_foto f JOIN dono d USING (pessoa_id) ORDER BY f.enviada_em, f.foto_id'
        ) as $f) {
            $codigos[(int) $f['raiz']] = $f['codigo'];
        }
        return $codigos;
    }

    /**
     * One photo, if whoever asks may see it.
     *
     * @param string    $tamanho  one of FotoQuadrada::LADOS: "grande" or "pequena"
     * @param int|null  $leitorId the person who is signed in
     * @param User|null $usuario  their login in the judge area, for HR
     * @return array{tipo: string, conteudo: string}
     * @throws Recusado NAO_EXISTE, with the same words when it does not exist and when it may not be seen
     */
    public function abrir(string $codigo, string $tamanho, ?int $leitorId, ?User $usuario): array
    {
        $foto = isset(FotoQuadrada::LADOS[$tamanho]) ? $this->banco->linha('SELECT pessoa_id, armazem, codigo FROM pessoa_foto WHERE codigo = ?', [$codigo]) : null;
        if ($foto !== null) {
            $donoId = $this->pessoas->sobrevivente((int) $foto['pessoa_id']);
            $leitorId = $leitorId === null ? null : $this->pessoas->sobrevivente($leitorId);
            if ($donoId === $leitorId || $this->acesso->pode($usuario, Permission::VOLUNTARIO_READ, $donoId) || ($leitorId !== null && $this->noMesmoEvento($leitorId, $donoId))) {
                $conteudo = $this->armazens->pelo($foto['armazem'])->ler(self::chave($foto['codigo'], $tamanho));
            }
        }
        return ['tipo' => FotoQuadrada::TIPO, 'conteudo' => $conteudo ?? throw new Recusado(Recusado::NAO_EXISTE, 'Esta foto não existe, ou você não pode ver.')];
    }

    /**
     * The person sends a photo, their first or another one. The one from
     * before is deleted.
     *
     * @return array{codigo: ?string, enviada_em: ?string, removida: null, trocada: null} as in ler()
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas the key is "foto"
     */
    public function salvar(int $pessoaId, #[\SensitiveParameter] string $arquivo): array
    {
        $this->gravar($pessoaId, $arquivo, Quem::pessoa());
        return $this->ler($pessoaId);
    }

    /**
     * HR puts another photo in the place of the person's, or gives one to
     * somebody who has none. They read the reason beside it until they send
     * another, and get an e-mail that says there is news. Their approval,
     * their sign-ups and their place stay as they are.
     *
     * @param string|null $vista the code of the photo HR had on the screen; null: there was none
     * @param string $programaId whose e-mail it is
     * @throws Recusado SEM_PERMISSAO; DESATUALIZADO when the photo is another one by now
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas the key is "motivo" or "foto"
     */
    public function trocar(int $pessoaId, #[\SensitiveParameter] string $arquivo, #[\SensitiveParameter] string $motivo, ?string $vista, User $autor, string $programaId): void
    {
        $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
        $motivo = self::motivo($motivo);
        $this->gravar(
            $pessoaId, $arquivo, Quem::usuario($autor->getUserId()),
            antes: function (array $registros) use ($vista): void {
                if (($this->atual($registros)['codigo'] ?? null) !== $vista) {
                    throw new Recusado(Recusado::DESATUALIZADO, 'A foto mudou enquanto a página estava aberta. Nada foi feito. Olhe a de agora.');
                }
            },
            depois: function (int $pessoaId, string $codigo, string $agora) use ($motivo, $autor, $programaId): void {
                $mudanca = $this->banco->inserir('pessoa_foto_remocao', ['pessoa_id' => $pessoaId, 'motivo' => $motivo, 'codigo_novo' => $codigo, 'autor_id' => $autor->getUserId(), 'criado_em' => $agora]);
                $this->aviso->avisar($mudanca, $pessoaId, $programaId);
            }
        );
    }

    /**
     * Another photo in the place of the one there is, if any.
     *
     * @param \Closure(int[]): void|null $antes with the person locked, before anything changes: may refuse
     * @param \Closure(int, string, string): void|null $depois the person, the code of the new photo and the time
     */
    private function gravar(int $pessoaId, #[\SensitiveParameter] string $arquivo, Quem $quem, ?\Closure $antes = null, ?\Closure $depois = null): void
    {
        $fotos = $this->vagas->usar(
            static fn(): array => FotoQuadrada::fazer($arquivo),
            static fn(): Throwable => Entrada::erro(self::CAMPO, 'Muitas pessoas estão enviando fotos agora. Espere um minuto e envie de novo.')
        );
        $nova = ['armazem' => $this->armazens->para(self::CONTEUDO), 'codigo' => bin2hex(random_bytes(16))];
        try {
            foreach ($fotos as $tamanho => $conteudo) {
                $this->armazens->pelo($nova['armazem'])->gravar(self::chave($nova['codigo'], $tamanho), $conteudo);
            }
            $antigas = $this->registro->pessoa($pessoaId, $quem, function () use ($pessoaId, $nova, $fotos, $antes, $depois): array {
                [$pessoaId] = $registros = $this->pessoas->travar($pessoaId);
                $antes === null || $antes($registros);
                $antigas = $this->tirar($pessoaId);
                $agora = $this->relogio->now()->format('Y-m-d H:i:s');
                $this->banco->inserir('pessoa_foto', ['pessoa_id' => $pessoaId] + $nova + ['bytes' => array_sum(array_map(strlen(...), $fotos)), 'enviada_em' => $agora]);
                $this->banco->executar('UPDATE pessoa_foto_remocao SET trocada_em = ? WHERE trocada_em IS NULL AND pessoa_id IN (' . Banco::marcas($registros) . ')', [$agora, ...$registros]);
                $depois === null || $depois($pessoaId, $nova['codigo'], $agora);
                return $antigas;
            });
        } catch (Throwable $e) {
            $this->apagarArquivos([$nova]);
            throw $e;
        }
        $this->apagarArquivos($antigas);
    }

    /** The person takes their own photo away. */
    public function apagar(int $pessoaId): void
    {
        $this->apagarArquivos($this->registro->pessoa($pessoaId, Quem::pessoa(), function () use ($pessoaId): array {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            return $this->tirar($pessoaId);
        }));
    }

    /**
     * HR takes it away, because it is not a photo of the person, for example.
     * They read the reason and are asked for another. Their approval, their
     * sign-ups and their place stay as they are.
     *
     * @throws Recusado SEM_PERMISSAO; ESTADO when there is no photo
     * @throws \Baja\Voluntario\Formulario\RespostasInvalidas the key is "motivo"
     */
    public function remover(int $pessoaId, #[\SensitiveParameter] string $motivo, User $autor): void
    {
        $this->acesso->exigir($autor, Permission::VOLUNTARIO_APPROVE, $pessoaId);
        $motivo = self::motivo($motivo);
        $this->apagarArquivos($this->registro->pessoa($pessoaId, Quem::usuario($autor->getUserId()), function () use ($pessoaId, $motivo, $autor): array {
            [$pessoaId] = $this->pessoas->travar($pessoaId);
            $antigas = $this->tirar($pessoaId);
            if ($antigas === []) {
                throw new Recusado(Recusado::ESTADO, 'Esta pessoa não tem mais foto.');
            }
            $this->banco->inserir('pessoa_foto_remocao', ['pessoa_id' => $pessoaId, 'motivo' => $motivo, 'autor_id' => $autor->getUserId(), 'criado_em' => $this->relogio->now()->format('Y-m-d H:i:s')]);
            return $antigas;
        }));
    }

    private static function motivo(#[\SensitiveParameter] string $motivo): string
    {
        $motivo = Entrada::texto($motivo, 'motivo');
        if ($motivo === '' || mb_strlen($motivo) > self::MOTIVO) {
            throw Entrada::erro('motivo', $motivo === '' ? 'Escreva o motivo. A pessoa vai ler.' : 'Use até ' . self::MOTIVO . ' letras.');
        }
        return $motivo;
    }

    /** The large photo, for the copy of the person's data. The caller has checked. Null: none. @throws Recusado ESTADO when it is on record and the file is lost */
    public function conteudo(int $pessoaId): ?string
    {
        $foto = $this->atual($this->pessoas->registros($pessoaId));
        return $foto === null ? null : $this->armazens->pelo($foto['armazem'])->ler(self::chave($foto['codigo'], 'grande'))
            ?? throw new Recusado(Recusado::ESTADO, 'O arquivo da foto desta pessoa se perdeu, e a cópia não ficaria completa. Veja "Photos" em docs/voluntarios.md.');
    }

    /** @param int[] $registros @return list<array{armazem: string, codigo: string}> for apagarArquivos(), once their rows are gone */
    public function arquivosDe(array $registros): array
    {
        return $this->banco->linhas('SELECT armazem, codigo FROM pessoa_foto WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
    }

    /**
     * Deletes the rows of the photos nobody needed since that day, counted
     * from the last of these: it was sent, the person asked to be a volunteer,
     * or a round they signed up to ended. Inside the
     * transaction of whoever calls, who then gives the result to
     * apagarArquivos(), once it is certain that the rows are gone.
     *
     * @return list<array{armazem: string, codigo: string}>
     */
    public function tirarVencidas(string $limite): array
    {
        $vencidas = $this->banco->linhas(
            Pessoas::DONO . ' SELECT f.foto_id, f.armazem, f.codigo FROM pessoa_foto f JOIN dono d USING (pessoa_id)
             WHERE f.enviada_em < ?
               AND NOT EXISTS (SELECT 1 FROM dono o JOIN voluntario_cadastro c USING (pessoa_id) WHERE o.raiz = d.raiz AND c.enviado_em >= ?)
               AND NOT EXISTS (SELECT 1 FROM dono o JOIN voluntario_inscricao i USING (pessoa_id) JOIN voluntario_candidatura c USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id) WHERE o.raiz = d.raiz AND r.fim >= DATE(?))',
            [$limite, $limite, $limite]
        );
        foreach (array_chunk(array_column($vencidas, 'foto_id'), 500) as $ids) {
            $this->banco->executar('DELETE FROM pessoa_foto WHERE foto_id IN (' . Banco::marcas($ids) . ')', $ids);
        }
        return array_map(static fn(array $f) => ['armazem' => $f['armazem'], 'codigo' => $f['codigo']], $vencidas);
    }

    /**
     * After their rows are gone. When the store does not answer, the files
     * wait for limpar(): what the person asked for is done all the same.
     *
     * @param list<array{armazem: string, codigo: string}> $fotos
     */
    public function apagarArquivos(array $fotos): void
    {
        foreach ($fotos as $f) {
            foreach (array_keys(FotoQuadrada::LADOS) as $tamanho) {
                try {
                    $this->armazens->pelo($f['armazem'])->apagar(self::chave($f['codigo'], $tamanho));
                } catch (Throwable $e) {
                    error_log('A photo without a row was not deleted, and waits for the daily clean-up: ' . $e->getMessage());
                }
            }
        }
    }

    /**
     * For the daily command: deletes the files that no row points to, and
     * counts the rows whose files are not there.
     *
     * A few of them are normal. Many mean something else: the database is an
     * older one, or the folder is not the right one. Then nothing is deleted,
     * until somebody who has looked runs it with $tudo. That also forgets the
     * photos whose files are lost, so that those people are asked again.
     *
     * @return array{sem_dono: int, perdidas: int, parou: bool} sem_dono: photos with files and no row, deleted unless "parou"; perdidas: rows without their files, deleted only with $tudo
     */
    public function limpar(bool $gravar, bool $tudo = false): array
    {
        $ontem = time() - 86400; // By the server's own clock, as the files. A photo being sent at this moment has files, and no row yet.
        $linhas = $this->banco->linhas('SELECT foto_id, armazem, codigo FROM pessoa_foto');
        [$semDono, $existem, $quantos] = [[], [], 0];
        $conhecidos = array_flip(array_map(static fn(array $f) => $f['armazem'] . ':' . $f['codigo'], $linhas));
        foreach (array_unique([...$this->armazens->nomes(), ...array_column($linhas, 'armazem')]) as $armazem) {
            foreach ($this->armazens->pelo($armazem)->listar(self::PASTA) as $chave => $quando) {
                $quantos++;
                $codigo = explode('-', basename($chave))[0];
                $existem[$chave] = true;
                if (!isset($conhecidos["$armazem:$codigo"]) && $quando < $ontem) {
                    $semDono[] = [$armazem, $chave, $codigo];
                }
            }
        }
        $perdidas = array_column(array_filter($linhas, static fn(array $f) => !isset($existem[self::chave($f['codigo'], 'grande')], $existem[self::chave($f['codigo'], 'pequena')])), 'foto_id');
        $parou = !$tudo && count($semDono) > self::ESTRANHO && count($semDono) > $quantos / 10;
        if ($gravar && !$parou) {
            foreach ($semDono as [$armazem, $chave]) {
                $this->armazens->pelo($armazem)->apagar($chave);
            }
        }
        if ($gravar && $tudo) {
            $this->registro->feito('foto.esquecer', Quem::sistema(), function () use ($perdidas): void {
                foreach (array_chunk($perdidas, 500) as $ids) {
                    $this->banco->executar('DELETE FROM pessoa_foto WHERE foto_id IN (' . Banco::marcas($ids) . ')', $ids);
                }
            }, static fn(): array => $perdidas === [] ? [] : [['depois' => ['fotos' => count($perdidas)]]]);
        }
        return ['sem_dono' => count(array_unique(array_column($semDono, 2))), 'perdidas' => count($perdidas), 'parou' => $parou];
    }

    /** Do both have a place, now, in the same event, which is not over? */
    private function noMesmoEvento(int $um, int $outro): bool
    {
        $comLugar = array_map(static fn(EstadoCandidatura $e) => $e->value, array_values(array_filter(EstadoCandidatura::cases(), static fn(EstadoCandidatura $e) => in_array($e, EstadoCandidatura::COM_LUGAR, true) || $e->conclusao() !== null)));
        $eventos = fn(int $pessoaId): array => $this->banco->coluna(
            'SELECT DISTINCT r.evento_id FROM voluntario_candidatura c JOIN voluntario_inscricao i USING (inscricao_id) JOIN voluntario_rodada r USING (rodada_id)
             WHERE r.evento_id IS NOT NULL AND r.resultado_publicado_em IS NOT NULL AND c.estado IN (' . Banco::marcas($comLugar) . ') AND i.pessoa_id IN (' . Banco::marcas($registros = $this->pessoas->registros($pessoaId)) . ')
               AND (SELECT MAX(u.fim) FROM voluntario_rodada u WHERE u.evento_id = r.evento_id) >= ?',
            [...$comLugar, ...$registros, $this->relogio->now()->format('Y-m-d')]
        );
        return array_intersect($eventos($um), $eventos($outro)) !== [];
    }

    /** The photo that counts. Two records joined into one may each have one: the newest. */
    private function atual(array $registros): ?array
    {
        return $this->banco->linha('SELECT armazem, codigo, enviada_em FROM pessoa_foto WHERE pessoa_id IN (' . Banco::marcas($registros) . ') ORDER BY enviada_em DESC, foto_id DESC LIMIT 1', $registros);
    }

    /** Deletes the rows, of every record of the person. @return list<array{armazem: string, codigo: string}> for apagarArquivos(), after the transaction */
    private function tirar(int $pessoaId): array
    {
        $registros = $this->pessoas->registros($pessoaId);
        $arquivos = $this->arquivosDe($registros);
        $this->banco->executar('DELETE FROM pessoa_foto WHERE pessoa_id IN (' . Banco::marcas($registros) . ')', $registros);
        return $arquivos;
    }

    /** The first two letters make a folder, so that none has thousands of files. */
    private static function chave(string $codigo, string $tamanho): string
    {
        return self::PASTA . '/' . substr($codigo, 0, 2) . "/$codigo-$tamanho.jpg";
    }
}
