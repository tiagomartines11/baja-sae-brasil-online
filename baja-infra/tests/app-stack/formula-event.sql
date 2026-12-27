-- A made-up Fórmula SAE event, 98FO, for Fórmula's site in this stack
-- (BAJAAPP-96). stack.sh loads it. Never part of the development seed, and
-- never for staging or production. Teams, schools and scores are invented.
--
-- It has what makes Fórmula different on the page: two classes that compete
-- apart in one event, each with its own provas and its own overall, whose ids
-- end in GEC and GEE as in the real event. Both have a prova named "Skid Pad".
-- Electric cars are stored as 100 + their number.
--
-- The year is 1998, before there was such a competition: no real event has
-- this code, and the PHP tests' own event (97FO, of 2097) stays the newest.
DELETE FROM evento WHERE evento_id = '98FO';

INSERT INTO evento (evento_id, titulo, nome, tipo, ano, menu, ativo, finalizado, spoilers, em_andamento, programa_id, data, local)
VALUES ('98FO', 'Fórmula inventada', 'Competição Fórmula inventada', 0, 1998,
        '[{"Combustão": ["98FO_GEC", "98FO_SKC", "98FO_ENC"]}, {"Elétrico": ["98FO_GEE", "98FO_SKE", "98FO_ENE"]}]',
        1, 1, 0, 1, 'FORMULA', '1 a 4 de Agosto de 1998', 'em Lugar Nenhum - SP');

INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado, presente) VALUES
    ('98FO', 1, 'ESCOLA INVENTADA UM', 'TUCANO RACING', 'SP', 1),
    ('98FO', 2, 'ESCOLA INVENTADA DOIS', 'CAPIVARA RACING', 'MG', 1),
    ('98FO', 3, 'ESCOLA INVENTADA TRES', 'MINUANO RACING', 'RS', 1),
    ('98FO', 4, 'ESCOLA INVENTADA QUATRO', 'JANGADA RACING', 'PE', 1),
    ('98FO', 101, 'ESCOLA INVENTADA UM', 'TUCANO ELETRICO', 'SP', 1),
    ('98FO', 102, 'ESCOLA INVENTADA CINCO', 'PEQUI ELETRICO', 'GO', 1);

INSERT INTO prova (evento_id, prova_id, nome, status, params, totals) VALUES
    ('98FO', 'SKC', 'Skid Pad', 1, '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number", "precision": 2}], "pontos": {"SKCPTS": "$NOTA"}}', '{}'),
    ('98FO', 'ENC', 'Enduro', 1, '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number", "precision": 2}], "pontos": {"ENCPTS": "$NOTA"}}', '{}'),
    ('98FO', 'SKE', 'Skid Pad', 1, '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number", "precision": 2}], "pontos": {"SKEPTS": "$NOTA"}}', '{}'),
    ('98FO', 'ENE', 'Enduro', 1, '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number", "precision": 2}], "pontos": {"ENEPTS": "$NOTA"}}', '{}');

-- Car 4 did not run the Enduro.
INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos) VALUES
    ('98FO', 'SKC', 1, '{"NOTA": 70.5}', '{}', '{"SKCPTS": 70.5}'),
    ('98FO', 'SKC', 2, '{"NOTA": 65}', '{}', '{"SKCPTS": 65}'),
    ('98FO', 'SKC', 3, '{"NOTA": 40.25}', '{}', '{"SKCPTS": 40.25}'),
    ('98FO', 'SKC', 4, '{"NOTA": 12}', '{}', '{"SKCPTS": 12}'),
    ('98FO', 'ENC', 1, '{"NOTA": 210}', '{}', '{"ENCPTS": 210}'),
    ('98FO', 'ENC', 2, '{"NOTA": 250.75}', '{}', '{"ENCPTS": 250.75}'),
    ('98FO', 'ENC', 3, '{"NOTA": 198}', '{}', '{"ENCPTS": 198}'),
    ('98FO', 'SKE', 101, '{"NOTA": 71}', '{}', '{"SKEPTS": 71}'),
    ('98FO', 'SKE', 102, '{"NOTA": 75}', '{}', '{"SKEPTS": 75}'),
    ('98FO', 'ENE', 101, '{"NOTA": 275}', '{}', '{"ENEPTS": 275}'),
    ('98FO', 'ENE', 102, '{"NOTA": 120.5}', '{}', '{"ENEPTS": 120.5}');

INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas) VALUES
    ('98FO_GEC', '98FO', 'Geral - Combustão', '| SKC | ENC |',
     '{"pos": "Total", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$SKCPTS", "header": "Skid Pad"}, {"val": "$ENCPTS", "header": "Enduro"}, {"val": "ROUND($SKCPTS + $ENCPTS, 2)", "header": "Total"}]}'),
    ('98FO_GEE', '98FO', 'Geral - Elétrico', '| SKE | ENE |',
     '{"pos": "Total", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$SKEPTS", "header": "Skid Pad"}, {"val": "$ENEPTS", "header": "Enduro"}, {"val": "ROUND($SKEPTS + $ENEPTS, 2)", "header": "Total"}]}'),
    ('98FO_SKC', '98FO', 'Skid Pad', '| SKC |', '{"pos": "Pontos", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$SKCPTS", "header": "Pontos"}]}'),
    ('98FO_ENC', '98FO', 'Enduro', '| ENC |', '{"pos": "Pontos", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$ENCPTS", "header": "Pontos"}]}'),
    ('98FO_SKE', '98FO', 'Skid Pad', '| SKE |', '{"pos": "Pontos", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$SKEPTS", "header": "Pontos"}]}'),
    ('98FO_ENE', '98FO', 'Enduro', '| ENE |', '{"pos": "Pontos", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$ENEPTS", "header": "Pontos"}]}');
