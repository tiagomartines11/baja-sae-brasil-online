-- Two made-up events for the browser tests of the notifications (BAJAAPP-153).
-- stack.sh loads this file. Never part of the seed, and never for staging or
-- production. Teams and schools are invented.
--
-- Only an event that is not over can be followed, so these two end a month
-- from now, whenever that is. The codes are of 1998: no real event has them.
--
--   capitao1, capitao2   may send 98NA's notifications
DELETE FROM push_mensagem WHERE evento_id IN ('98NA', '98NB');
DELETE FROM user_role WHERE scope_id IN ('98NA', '98NB');
DELETE FROM evento WHERE evento_id IN ('98NA', '98NB');

INSERT INTO evento (evento_id, titulo, nome, tipo, ano, menu, ativo, finalizado, spoilers, em_andamento, programa_id, data, local, data_inicio, data_fim) VALUES
    ('98NA', 'Evento dos avisos', 'Evento dos avisos', 0, 1998, '[]', 1, 0, 0, 0, 'BAJA', '', 'em Lugar Nenhum - SP', CURDATE() + INTERVAL 27 DAY, CURDATE() + INTERVAL 30 DAY),
    ('98NB', 'Outro evento', 'Outro evento', 0, 1998, '[]', 1, 0, 0, 0, 'BAJA', '', 'em Lugar Nenhum - SP', CURDATE() + INTERVAL 57 DAY, CURDATE() + INTERVAL 60 DAY);

INSERT INTO equipe (evento_id, equipe_id, escola, escola_curto, equipe, equipe_curto, estado, presente) VALUES
    ('98NA', 1, 'ESCOLA INVENTADA UM', 'EI-1', 'Tucano', 'Tucano', 'SP', 1),
    ('98NA', 2, 'ESCOLA INVENTADA DOIS', 'EI-2', 'Capivara', 'Capivara', 'MG', 1),
    ('98NA', 3, 'ESCOLA INVENTADA TRES', 'EI-3', 'Minuano', 'Minuano', 'RS', 1),
    ('98NA', 12, 'ESCOLA DE SÃO LONGE', 'EI-12', 'Jangada', 'Jangada', 'PE', 1);

INSERT INTO user_role (user_id, role_id, scope_type, scope_id, granted_by, granted_at, valid_until)
SELECT u.user_id, r.role_id, 'evento', '98NA', NULL, NOW(), NULL
FROM user u JOIN role r ON r.code = 'event_manager'
WHERE u.username IN ('capitao1', 'capitao2');
