# shellcheck shell=bash
#
# backup-tables.sh — which backups keep the rows of each table of
# baja_resultados (BAJAAPP-164).
#
# Sourced by backup-lib.sh, never run.
#
# EVERY TABLE OF baja_resultados IS ON EXACTLY ONE OF THREE LISTS:
#
#   every tier      daily/, monthly/ and yearly/
#   daily only      daily/ alone, which is kept for 35 days
#   no backup       nowhere (backup_excluded_tables in backup-lib.sh)
#
# MADE A NEW TABLE? Put it on one list. tests/backup/daily-only-tables.sh
# fails in CI until you do. To choose, ask: "somebody is erased today. May a
# copy of this table still have them in two years?" If not: daily only.
#
# TWO DUMPS, EACH COMPLETE BY ITSELF. The names below are what the files on
# the Shared Drive are called:
#
#   baja_resultados           every table's rows. Goes to daily/ and nowhere
#                             else.
#   baja_resultados-reduced   the "daily only" tables are there and EMPTY.
#                             Goes to monthly/ and yearly/, and to daily/ too,
#                             so that the weekly check restores it.
#
# Neither needs the other, so a restore is always one file and one moment.

# Rows kept in every tier: events, results, teams, queues, certificates, the
# judge area's logins and roles. Two that look as if they belonged below:
#   exclusao_pessoa            says which records were erased, by a random code,
#                              and nothing about the person
#   certificado_lote_correcao  what the CPF of a certificate was corrected from.
#                              The certificate itself is kept, with the CPF
backup_every_tier_tables() {
    printf '%s\n' \
        area_atuacao atividade_catalogo \
        campus cargo certificado_lote_correcao comite comite_funcao config_historico \
        contagem_arquivo contagem_decisao contagem_dispositivo contagem_fonte \
        contagem_fonte_usuario contagem_ocorrencia contagem_passagem \
        contagem_total contagem_volta \
        curso \
        equipe equipe_historico equipe_permanente \
        evento evento_arquivamento evento_link \
        exclusao_pessoa \
        fila fila_aviso fila_historico \
        input instituicao log nota_apagada nota_envio \
        participantes premiacao programa propel_migration prova \
        push_mensagem push_processo \
        recalculo resultado resultado_oficial resultado_oficial_item \
        resultado_oficial_linha \
        role role_audit role_permission \
        senha timer tipo_credencial tipo_vinculo tournament \
        user user_role
}

# Rows kept only in daily/. Four groups:
#   pessoa*         a person's record and everything that hangs from it
#   voluntario_*    the volunteers' area, its settings included: one rule for
#                   the whole area is one that nobody gets wrong
#   push_*          the addresses of people's devices, and what follows from
#                   them. An old address is of no use.
#   certificado_requerimento
#                   what somebody wrote because their certificate was wrong:
#                   CPF, name, e-mail, telephone. The site deletes the closed
#                   ones after some time, and a copy kept for years would undo it
backup_daily_only_tables() {
    printf '%s\n' \
        certificado_requerimento \
        pessoa pessoa_acesso_restrito pessoa_area pessoa_cargo pessoa_comite \
        pessoa_conta_mudanca pessoa_credencial pessoa_documento \
        pessoa_duplicata pessoa_email pessoa_email_correcao \
        pessoa_email_pendente pessoa_formacao \
        pessoa_foto pessoa_foto_remocao pessoa_link pessoa_nome_mudanca \
        pessoa_participacoes pessoa_relacao_avaliacao pessoa_relacao_equipe \
        pessoa_relacao_restricao pessoa_situacao pessoa_vinculo \
        voluntario_aceite voluntario_alocacao voluntario_alocacao_envio \
        voluntario_alocacao_resposta voluntario_atividade \
        voluntario_atividade_lider voluntario_cadastro \
        voluntario_cadastro_mudanca voluntario_campanha \
        voluntario_campanha_excecao voluntario_candidatura \
        voluntario_candidatura_mudanca voluntario_demanda \
        voluntario_demanda_atividade voluntario_demanda_mudanca \
        voluntario_disponibilidade voluntario_email voluntario_email_modelo \
        voluntario_email_servico voluntario_envio voluntario_formulario \
        voluntario_formulario_versao voluntario_historico \
        voluntario_historico_apontamento voluntario_importacao \
        voluntario_inclusao voluntario_inscricao voluntario_item \
        voluntario_item_pessoa voluntario_lembrete voluntario_papel_dado \
        voluntario_pedido_chefe voluntario_pergunta voluntario_pergunta_opcao \
        voluntario_preferencia voluntario_presenca voluntario_programa \
        voluntario_registro voluntario_regra_versao voluntario_remetente \
        voluntario_resposta voluntario_resposta_item voluntario_retencao \
        voluntario_rodada voluntario_rodada_mudanca voluntario_secao \
        voluntario_selecao voluntario_selecao_alteracao \
        voluntario_selecao_aprovacao voluntario_selecao_candidato \
        voluntario_texto \
        push_aparelho push_envio push_segue
}

# ----- The dumps -----

# Every dump a run makes. The complete one first: see BACKUP_DATABASES.
# shellcheck disable=SC2034  # consumed by the scripts that source this file
BACKUP_DUMPS=(baja_resultados baja_resultados-reduced phpbb_baja phpbb_formula)

# The database a dump is of: baja_resultados-reduced -> baja_resultados.
backup_dump_database() { printf '%s' "${1%-reduced}"; }

backup_is_reduced_dump() { [[ "$1" == *-reduced ]]; }

# The artifacts of a tier, one per line, WRITTEN OUT IN FULL. Nothing is
# worked out from what the run made, so a complete dump cannot reach a tier
# that is kept for years because something else was missing. A file named here
# that does not exist ends the run (upload_tier in backup-db.sh).
backup_tier_artifacts() {
    case "$1" in
        daily)
            printf '%s\n' \
                baja_resultados.sql.gz.age \
                baja_resultados-reduced.sql.gz.age \
                phpbb_baja.sql.gz.age \
                phpbb_formula.sql.gz.age \
                phpbb_baja-files.tar.gz.age \
                phpbb_formula-files.tar.gz.age \
                baja-app-sons.tar.gz.age \
                baja-arquivos.tar.gz.age \
                erasure-log.jsonl.age
            ;;
        # Kept for 24 months: no complete baja_resultados, and no photos
        # (baja-arquivos). The pruner removes the phpbb_* ones after six.
        monthly)
            printf '%s\n' \
                baja_resultados-reduced.sql.gz.age \
                phpbb_baja.sql.gz.age \
                phpbb_formula.sql.gz.age \
                phpbb_baja-files.tar.gz.age \
                phpbb_formula-files.tar.gz.age \
                baja-app-sons.tar.gz.age \
                erasure-log.jsonl.age
            ;;
        # Kept for good. The certificate archive is the reason to, and it does
        # not extend to forum history.
        yearly)
            printf '%s\n' baja_resultados-reduced.sql.gz.age
            ;;
        *) return 1 ;;
    esac
}

# ----- What a dump leaves empty -----

# These three FAIL when the database does not answer, and callers must take
# their output with x="$(...)" || die: an empty answer taken for "nothing to
# leave out" would put everybody's data in a copy that is kept for years.

backup_existing_tables() {
    local tables
    tables="$(db_query_nodb "SELECT TABLE_NAME FROM information_schema.TABLES
        WHERE TABLE_SCHEMA='$1' AND TABLE_TYPE='BASE TABLE'")" || return 1
    [[ -n "$tables" ]] || return 1
    LC_ALL=C sort <<< "$tables"
}

# The tables of baja_resultados that exist now and are on no list. A list
# cannot know about a table made by hand on the server.
backup_unlisted_tables() {
    local existing
    existing="$(backup_existing_tables baja_resultados)" || return 1
    LC_ALL=C comm -23 <(printf '%s\n' "$existing") \
        <({ backup_every_tier_tables; backup_daily_only_tables; backup_excluded_tables baja_resultados; } | LC_ALL=C sort)
}

# The tables whose rows a dump leaves out, besides backup_excluded_tables.
# Nothing for a complete dump. For the reduced one, the "daily only" tables and
# any table on no list: keeping its rows for years is the mistake that cannot
# be undone, and the complete dump has them anyway.
backup_emptied_tables() {
    backup_is_reduced_dump "$1" || return 0
    local existing
    existing="$(backup_existing_tables "$(backup_dump_database "$1")")" || return 1
    LC_ALL=C comm -23 <(printf '%s\n' "$existing") \
        <({ backup_every_tier_tables; backup_excluded_tables baja_resultados; } | LC_ALL=C sort)
}

# ----- How a reduced dump says what it is -----
#
# Its first line, so that a file that was renamed or copied still says it.
# restore-db.sh reads it back. To MySQL it is a comment.
BACKUP_REDUCED_MARK='-- BAJA BACKUP: REDUCED COPY. These tables are empty on purpose:'

# The tables a dump file says it left empty; nothing for a complete one.
backup_reduced_tables_of_file() {
    local first
    IFS= read -r first < "$1" || true
    [[ "$first" == "$BACKUP_REDUCED_MARK"* ]] || return 0
    tr ' ' '\n' <<< "${first#"$BACKUP_REDUCED_MARK"}" | grep . || true
}
