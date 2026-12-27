-- A made-up Fórmula SAE event, 97FO, for the tests that check two programs
-- live side by side (BAJAAPP-96). Loaded by tests/Support/FormulaEvent.php
-- and deleted after each test; never part of the dev seed. 97, a year no
-- real event has, so that deleting it can never delete one. Teams, schools
-- and scores are invented.
--
-- It is the event most likely to get in Baja's way: the newest of all, a
-- Nacional, listed (ativo), its program's default event (em_andamento), not
-- finished, and with an open queue.
INSERT INTO evento (evento_id, titulo, nome, tipo, ano, menu, ativo, finalizado, spoilers, em_andamento, programa_id)
VALUES ('97FO', 'Fixture Formula', 'Evento de teste (Fórmula)', 0, 2097,
        '[{"Estáticos": ["97FO_CST"]}]', 1, 0, 0, 1, 'FORMULA');

INSERT INTO equipe (evento_id, equipe_id, escola, equipe, estado, presente) VALUES
    ('97FO', 1, 'ESCOLA INVENTADA UM', 'FORMULA TESTE 1', 'SP', 1),
    ('97FO', 101, 'ESCOLA INVENTADA DOIS', 'FORMULA TESTE 101', 'MG', 1);

INSERT INTO prova (evento_id, prova_id, nome, status, params, totals) VALUES
    ('97FO', 'CST', 'Custos', 1,
     '{"inputs": [{"code": "NOTA", "name": "Nota", "type": "number", "precision": 2}], "pontos": {"CSTPTS": "$NOTA"}}',
     '{}');

INSERT INTO input (evento_id, prova_id, equipe_id, dados, vars, pontos) VALUES
    ('97FO', 'CST', 1, '{"NOTA": 80}', '{}', '{"CSTPTS": 80}'),
    ('97FO', 'CST', 101, '{"NOTA": 90}', '{}', '{"CSTPTS": 90}');

INSERT INTO resultado (resultado_id, evento_id, nome, inputs, colunas) VALUES
    ('97FO_CST', '97FO', 'Custos', '| CST |',
     '{"pos": "Pontos", "colunas": [{"val": "Pos", "header": "Pos"}, {"val": "EquipeNum", "header": "#"}, {"val": "Equipe", "header": "Equipe"}, {"val": "$CSTPTS", "header": "Pontos"}]}');

INSERT INTO fila (evento_id, fila_id, nome, status) VALUES
    ('97FO', 1, 'Fila da Formula', 1);
