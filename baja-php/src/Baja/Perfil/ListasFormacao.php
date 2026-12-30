<?php
declare(strict_types=1);

namespace Baja\Perfil;

use Baja\Pessoa\Banco;
use Baja\Voluntario\Cadastros;

/**
 * Courses and schools to suggest while somebody writes their education
 * (BAJAAPP-141). Only suggestions: a text that is in no list is accepted.
 *
 * The courses are a list of the program, from its JSON file. The schools are
 * those of the teams of every event, as the event's staff wrote them: there is
 * no registry of schools yet. That is why pessoa_formacao keeps the code of
 * the list next to the text. When a registry comes, only this class and the
 * codes change, and what people wrote stays.
 *
 * Nothing here is about a person.
 */
final class ListasFormacao
{
    private const QUANTAS = 10;
    private const MINIMO = 2;

    /** @var array<string, array<string, array{codigo: string, nome: string, siglas: string[], vezes: int}>> already read in this request */
    private array $lidas = [];

    public function __construct(private Banco $banco, private Cadastros $cadastros)
    {
    }

    /** @return list<array{codigo: string, nome: string}> the best first; empty for less than two letters */
    public function cursos(string $programaId, string $digitado): array
    {
        return self::procurar($this->listaDeCursos($programaId), $digitado);
    }

    /** @return list<array{codigo: string, nome: string}> the best first; empty for less than two letters */
    public function escolas(string $digitado): array
    {
        return self::procurar($this->listaDeEscolas(), $digitado);
    }

    /** The course of the list with this name, however it was written. Not by its short names: "ADS" stays as the person wrote it. @return array{codigo: string, nome: string}|null */
    public function curso(string $programaId, ?string $nome): ?array
    {
        return self::deNome($this->listaDeCursos($programaId), $nome);
    }

    /** The same for a school. @return array{codigo: string, nome: string}|null */
    public function escola(?string $nome): ?array
    {
        return self::deNome($this->listaDeEscolas(), $nome);
    }

    /** By name, the one of the nearest program when two have it. */
    private function listaDeCursos(string $programaId): array
    {
        if (!isset($this->lidas["cursos/$programaId"])) {
            $lista = [];
            foreach ($this->cadastros->programaEAcima($programaId) as $programa) {
                foreach ($this->banco->linhas('SELECT codigo, nome, siglas FROM curso WHERE programa_id = ? AND ativo = 1 ORDER BY ordem, nome', [$programa]) as $c) {
                    $lista[Busca::chave($c['nome'])] ??= ['codigo' => $c['codigo'], 'nome' => $c['nome'], 'siglas' => $c['siglas'] === null ? [] : explode(',', $c['siglas']), 'vezes' => 0];
                }
            }
            $this->lidas["cursos/$programaId"] = $lista;
        }
        return $this->lidas["cursos/$programaId"];
    }

    /** By name. The same school written in two ways is there once, as in the newest event, or as in the newest that did not write it all in capitals; "vezes" is how many teams it had. */
    private function listaDeEscolas(): array
    {
        if (!isset($this->lidas['escolas'])) {
            $lista = [];
            foreach ($this->banco->linhas('SELECT q.escola, q.escola_curto, COUNT(*) AS vezes, MAX(e.ano) AS ano FROM equipe q JOIN evento e USING (evento_id) WHERE e.teste = 0 GROUP BY q.escola, q.escola_curto ORDER BY ano DESC, vezes DESC, q.escola') as $e) {
                $nome = Entrada::linha($e['escola'], 'escola', 1000);
                $chave = Busca::chave((string) $nome);
                if (preg_match('/\p{L}{2}/u', $chave) !== 1) {
                    continue; // "-", or a number: not a school.
                }
                $lista[$chave] ??= ['codigo' => Busca::codigo($nome), 'nome' => $nome, 'siglas' => [], 'vezes' => 0];
                if ($lista[$chave]['nome'] === mb_strtoupper($lista[$chave]['nome'])) {
                    $lista[$chave]['nome'] = $nome === mb_strtoupper($nome) ? $lista[$chave]['nome'] : $nome;
                }
                $lista[$chave]['vezes'] += (int) $e['vezes'];
                $lista[$chave]['siglas'][] = (string) $e['escola_curto'];
            }
            $this->lidas['escolas'] = $lista;
        }
        return $this->lidas['escolas'];
    }

    private static function procurar(array $lista, string $digitado): array
    {
        if (mb_strlen(Busca::chave($digitado)) < self::MINIMO) {
            return [];
        }
        $achados = [];
        foreach (array_values($lista) as $lugar => $l) {
            $distancia = Busca::distancia($digitado, $l['nome'], $l['siglas']);
            if ($distancia !== null) {
                $achados[] = [[$distancia, -$l['vezes'], $lugar], ['codigo' => $l['codigo'], 'nome' => $l['nome']]];
            }
        }
        sort($achados);
        return array_slice(array_column($achados, 1), 0, self::QUANTAS);
    }

    private static function deNome(array $lista, ?string $nome): ?array
    {
        return $nome === null || !isset($lista[Busca::chave($nome)]) ? null : array_intersect_key($lista[Busca::chave($nome)], ['codigo' => 0, 'nome' => 0]);
    }
}
