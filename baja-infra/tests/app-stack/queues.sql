-- A made-up event for the browser tests of the queues (BAJAAPP-149). The
-- tests create the queues themselves, one each, so that they can run side by
-- side. stack.sh loads this file. Never part of the seed, and never for
-- staging or production. Teams and schools are invented.
--
--   capitao1, capitao2   manage every queue of the event
--   orientador2          gets a car's access from a manager, in the tests
--
-- The year is 1998, as in formula-event.sql: no real event has this code.
DELETE FROM senha WHERE evento_id = '98FL';
DELETE FROM fila_historico WHERE evento_id = '98FL';
DELETE FROM fila_aviso WHERE evento_id = '98FL';
DELETE FROM fila WHERE evento_id = '98FL';
DELETE FROM user_role WHERE scope_id = '98FL';
DELETE FROM evento WHERE evento_id = '98FL';

INSERT INTO evento (evento_id, titulo, nome, tipo, ano, menu, ativo, finalizado, spoilers, em_andamento, programa_id, data, local) VALUES
    ('98FL', 'Evento das filas', 'Evento das filas', 0, 1998, '[]', 1, 0, 0, 0, 'BAJA', '1 a 4 de Março de 1998', 'em Lugar Nenhum - SP');

-- Car 9 has a name as long as the longest real ones.
INSERT INTO equipe (evento_id, equipe_id, escola, escola_curto, equipe, equipe_curto, estado, presente) VALUES
    ('98FL', 1, 'ESCOLA INVENTADA UM', 'EI-1', 'Tucano', 'Tucano', 'SP', 1),
    ('98FL', 2, 'ESCOLA INVENTADA DOIS', 'EI-2', 'Capivara', 'Capivara', 'MG', 1),
    ('98FL', 3, 'ESCOLA INVENTADA TRES', 'EI-3', 'Minuano', 'Minuano', 'RS', 1),
    ('98FL', 4, 'ESCOLA INVENTADA QUATRO', 'EI-4', 'Jangada', 'Jangada', 'PE', 1),
    ('98FL', 5, 'ESCOLA INVENTADA CINCO', 'EI-5', 'Pequi', 'Pequi', 'GO', 1),
    ('98FL', 9, 'ESCOLA INVENTADA NOVE', 'EI-9', 'Quero-Quero do Planalto Central', 'Quero-Quero', 'SC', 1);

INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
SELECT u.user_id, r.role_id, 'evento', '98FL', NULL, NOW(), NULL
FROM user u JOIN role r ON r.code = 'event_manager'
WHERE u.username IN ('capitao1', 'capitao2');
