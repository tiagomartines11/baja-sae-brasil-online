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
    /** Nothing in the system uses these yet, so the text does not promise a use. */
    private const SO_PARA_VER = 'É opcional. Quem cuida dos voluntários vê no seu cadastro.';

    /** João's words (2026-12-27). The privacy notice has to say the same. */
    private const PARA_QUE_A_FOTO = 'Para o RH e os outros voluntários do evento reconhecerem você. Use uma foto nítida do seu rosto, como a de um documento, e não uma foto produzida como as de redes sociais.';

    /** A reason here is a promise to the person: only a use that SAE confirmed. */
    private const CAMPOS = [
        'contato.telefone' => [true, 'Para o RH falar com você, também pelo WhatsApp.'],
        'identificacao.nome' => [true, 'Sai assim no seu certificado.'],
        'identificacao.cpf' => [true, 'Identifica você de um ano para o outro, e é usado nos certificados.'],
        'formacao.formacoes' => [true, 'Alguns eventos têm inscrições separadas para quem ainda não é formado.'],
        'trabalho.empresa' => [false, self::SO_PARA_VER],
        'trabalho.cidade' => [false, self::SO_PARA_VER],
        'trabalho.areas' => [false, self::SO_PARA_VER],
        'trabalho.outras_areas' => [false, 'É opcional. Separe por vírgulas. Quem cuida dos voluntários vê no seu cadastro.'],
        'historico.fatos' => [false, 'A sua experiência conta na hora de escolher as atividades.'],
        'equipes.texto' => [true, 'Para ninguém avaliar uma equipe com que tem vínculo.'],
        'preferencias.camiseta' => [false, 'Para a camiseta do evento. Você confirma antes.'],
        'preferencias.recebe_convites' => [false, 'Para avisarmos quando abrir um evento.'],
        'preferencias.guardadas' => [false, 'Você pediu para guardar, para não escrever de novo no próximo evento.'],
    ];

    /** @param Cartao[] $cartoes */
    public function __construct(private Clock $relogio, private RegistroCadastro $registro, private FichaPessoa $ficha, private Programas $programas, private array $cartoes)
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

    public function campos(string $programaId): array
    {
        $foto = $this->programas->foto($programaId);
        return array_map(static fn(array $c) => ['obrigatorio' => $c[0], 'porque' => $c[1]], self::CAMPOS)
            + ($foto === null ? [] : ['foto.foto' => ['obrigatorio' => $foto === Programas::FOTO_OBRIGATORIA, 'porque' => self::PARA_QUE_A_FOTO]]);
    }

    public function cartoes(): array
    {
        return $this->cartoes;
    }

    /** Their rank today, and the committees they sit in: "Juiz", "Comitê nacional (Coordenador)". */
    public function papeis(int $pessoaId, string $programaId): array
    {
        $hoje = $this->relogio->now()->format('Y-m-d');
        $cargo = $this->ficha->cargoEm($pessoaId, $programaId, $hoje);
        return [...($cargo === null ? [] : [$cargo['nome']]), ...array_map(static fn(array $c) => "{$c['comite']} ({$c['funcao']})", $this->ficha->comitesEm($pessoaId, $programaId, $hoje))];
    }
}
