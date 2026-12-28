-- Two made-up events with a tournament that is still running, for the browser
-- tests of the brackets (BAJAAPP-81): 98BT on Baja's site and 98FT on
-- Fórmula's. In the development seed every tournament is over. stack.sh loads
-- this file. Never part of the seed, and never for staging or production.
-- Teams, schools and results are invented.
--
-- The bracket has 16 places and 13 cars, so 3 cars went through without an
-- opponent. The first round is done but for match 8. How a bracket is stored:
-- the first comment of Baja\Api\Resultados\TorneioEndpoint.
--
-- Spoilers are on, as they usually are at that point of an event: the API must
-- then send no seeds, although the classification is stored.
--
-- The year is 1998, as in formula-event.sql: no real event has these codes.
DELETE FROM evento WHERE evento_id IN ('98BT', '98FT');

INSERT INTO evento (evento_id, titulo, nome, tipo, ano, menu, ativo, finalizado, spoilers, em_andamento, programa_id, data, local) VALUES
    ('98BT', 'Torneio inventado', 'Torneio inventado', 0, 1998, '[{"Dinâmicas": ["98BT_SPR"]}]', 1, 0, 1, 0, 'BAJA', '1 a 4 de Março de 1998', 'em Lugar Nenhum - SP'),
    ('98FT', 'Torneio inventado', 'Torneio inventado', 0, 1998, '[{"Dinâmicas": ["98FT_SPR"]}]', 1, 0, 1, 0, 'FORMULA', '1 a 4 de Março de 1998', 'em Lugar Nenhum - SP');

-- Car 13 has no short names, as in old events. Car 9's are as long as the
-- longest real ones.
INSERT INTO equipe (evento_id, equipe_id, escola, escola_curto, equipe, equipe_curto, estado, presente) VALUES
    ('98BT', 1, 'ESCOLA INVENTADA UM', 'EI-1', 'TUCANO', 'Tucano', 'SP', 1),
    ('98BT', 2, 'ESCOLA INVENTADA DOIS', 'EI-2', 'CAPIVARA', 'Capivara', 'MG', 1),
    ('98BT', 3, 'ESCOLA INVENTADA TRES', 'EI-3', 'MINUANO', 'Minuano', 'RS', 1),
    ('98BT', 4, 'ESCOLA INVENTADA QUATRO', 'EI-4', 'JANGADA', 'Jangada', 'PE', 1),
    ('98BT', 5, 'ESCOLA INVENTADA CINCO', 'EI-5', 'PEQUI', 'Pequi', 'GO', 1),
    ('98BT', 6, 'ESCOLA INVENTADA SEIS', 'EI-6', 'MANDACARU', 'Mandacaru', 'BA', 1),
    ('98BT', 7, 'ESCOLA INVENTADA SETE', 'EI-7', 'IPE', 'Ipê', 'PR', 1),
    ('98BT', 8, 'ESCOLA INVENTADA OITO', 'EI-8', 'SABIA', 'Sabiá', 'MG', 1),
    ('98BT', 9, 'ESCOLA INVENTADA NOVE', 'EI-NOVE - Campus', 'QUERO-QUERO DO PLANALTO', 'Quero-Quero do Planalto', 'SC', 1),
    ('98BT', 10, 'ESCOLA INVENTADA DEZ', 'EI-10', 'CARCARA', 'Carcará', 'CE', 1),
    ('98BT', 11, 'ESCOLA INVENTADA ONZE', 'EI-11', 'JATOBA', 'Jatobá', 'MT', 1),
    ('98BT', 12, 'ESCOLA INVENTADA DOZE', 'EI-12', 'TATU', 'Tatu', 'SP', 1),
    ('98BT', 13, 'ESCOLA INVENTADA TREZE', NULL, 'ARAUCARIA', NULL, 'PR', 1);

INSERT INTO prova (evento_id, prova_id, nome, status, params, totals) VALUES
    ('98BT', 'SPR', 'Super Prime', 1, '{"type": "tournament", "status": {"frozen": true, "classification": [1, 2, 3, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13]}}', '{}');

INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas) VALUES
    ('98BT_SPR', '98BT', 'Super Prime', '| SPR |', '{"type": "tournament"}');

INSERT INTO tournament (evento_id, prova_id, match_id, round, equipe1_id, equipe2_id, winner, dados) VALUES
    ('98BT', 'SPR', 1, '3', '1', 'WO', 1, NULL),
    ('98BT', 'SPR', 2, '3', '8', '9', 9, NULL),
    ('98BT', 'SPR', 3, '3', '4', '13', 4, NULL),
    ('98BT', 'SPR', 4, '3', '5', '12', 12, NULL),
    ('98BT', 'SPR', 5, '3', '2', 'WO', 2, NULL),
    ('98BT', 'SPR', 6, '3', '7', '10', 7, NULL),
    ('98BT', 'SPR', 7, '3', '3', 'WO', 3, NULL),
    ('98BT', 'SPR', 8, '3', '6', '11', NULL, NULL),
    ('98BT', 'SPR', 9, '2', '1', '9', 9, NULL),
    ('98BT', 'SPR', 10, '2', '4', '12', NULL, NULL),
    ('98BT', 'SPR', 11, '2', '2', '7', NULL, NULL),
    ('98BT', 'SPR', 12, '2', '3', 'win8', NULL, NULL),
    ('98BT', 'SPR', 13, '1', '9', 'win10', NULL, '{"bestof": 3, "win1": 0, "win2": 0}'),
    ('98BT', 'SPR', 14, '1', 'win11', 'win12', NULL, '{"bestof": 3, "win1": 0, "win2": 0}'),
    ('98BT', 'SPR', 15, '0', 'win13', 'win14', NULL, '{"bestof": 3, "win1": 0, "win2": 0}'),
    ('98BT', 'SPR', 16, '-1', 'los13', 'los14', NULL, '{"bestof": 3, "win1": 0, "win2": 0}');

-- The same event for Fórmula.
INSERT INTO equipe (evento_id, equipe_id, escola, escola_curto, equipe, equipe_curto, estado, presente)
    SELECT '98FT', equipe_id, escola, escola_curto, equipe, equipe_curto, estado, presente FROM equipe WHERE evento_id = '98BT';
INSERT INTO prova (evento_id, prova_id, nome, status, params, totals)
    SELECT '98FT', prova_id, nome, status, params, totals FROM prova WHERE evento_id = '98BT';
INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas)
    SELECT '98FT_SPR', '98FT', nome, inputs, colunas FROM resultado WHERE evento_id = '98BT';
INSERT INTO tournament (evento_id, prova_id, match_id, round, equipe1_id, equipe2_id, winner, dados)
    SELECT '98FT', prova_id, match_id, round, equipe1_id, equipe2_id, winner, dados FROM tournament WHERE evento_id = '98BT';
