<?php
declare(strict_types=1);

namespace Baja\Voluntario;

use Baja\Perfil\Cartao;
use Baja\Perfil\ParteDaPlataforma;
use Baja\Pessoa\FichaPessoa;
use Baja\Rbac\Clock;

/** What volunteering asks of the profile, and why (BAJAAPP-135). */
final class ParteVoluntarios implements ParteDaPlataforma
{
    private const CAMPOS = [
        'contato.telefone' => [true, 'Para falarmos com você durante o evento.'],
        'identificacao.nome' => [true, 'Sai assim no seu certificado.'],
        'identificacao.cpf' => [true, 'Identifica você de um ano para o outro, e é usado no seguro.'],
        'formacao.formacoes' => [true, 'Alguns eventos têm inscrições separadas para quem está na graduação.'],
        'trabalho.empresa' => [false, 'Ajuda a escolher a atividade certa para você.'],
        'trabalho.cidade' => [false, 'Ajuda a organizar as viagens.'],
        'trabalho.areas' => [false, 'Ajuda a escolher a atividade certa para você.'],
        'historico.fatos' => [false, 'A sua experiência conta na hora de escolher as atividades.'],
        'equipes.texto' => [true, 'Para ninguém avaliar uma equipe com que tem vínculo.'],
        'preferencias.camiseta' => [false, 'Para a camiseta do evento. Você confirma antes.'],
        'preferencias.recebe_convites' => [false, 'Para avisarmos quando abrir um evento.'],
        'preferencias.guardadas' => [false, 'Você pediu para guardar, para não escrever de novo no próximo evento.'],
    ];

    /** @param Cartao[] $cartoes */
    public function __construct(private Clock $relogio, private RegistroCadastro $registro, private FichaPessoa $ficha, private array $cartoes)
    {
    }

    public function codigo(): string
    {
        return 'voluntarios';
    }

    /** Whoever asked to be one, or was brought by an import. */
    public function participa(int $pessoaId, string $programaId): bool
    {
        return ($this->registro->vale($programaId, $pessoaId)['estado'] ?? EstadoCadastro::RASCUNHO->value) !== EstadoCadastro::RASCUNHO->value;
    }

    public function campos(): array
    {
        return array_map(static fn(array $c) => ['obrigatorio' => $c[0], 'porque' => $c[1]], self::CAMPOS);
    }

    public function cartoes(): array
    {
        return $this->cartoes;
    }

    /** Their rank today. */
    public function papeis(int $pessoaId, string $programaId): array
    {
        $cargo = $this->ficha->cargoEm($pessoaId, $programaId, $this->relogio->now()->format('Y-m-d'));
        return $cargo === null ? [] : [$cargo['nome']];
    }
}
