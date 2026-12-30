# shellcheck shell=bash
# Users and roles: the admin pages that create users and give or take their
# roles (BAJAAPP-76), and the bulk page for teams' queue codes. Read by ../http-test.sh, which defines form_case,
# php_in_app, the sessions ($SID_ADM ...) and $EVT (28SU).
#
# Each form_case reads: "who submits it, the page that shows the form, where
# the form posts, a bit of PHP printing what the form changes, and the
# fields". See the runner for the five things checked for each.
#
# A new user has to have a forum account. The dev forum has two that are no
# user here, orientador1 and orientador2: the pages below add them, and the
# runner's cleanup removes their rows again, whatever happens. Every other user
# made here is called ZZCsrf..., which it removes too.
EXTRA_CLEANUP+='
        \Propel\Runtime\Propel::getConnection()->exec("DELETE FROM user WHERE username IN (\"orientador1\", \"orientador2\") AND user_id NOT IN (SELECT user_id FROM user_role)");'

# A user's team queue codes (the one kind of legacy code still written),
# or "nao existe" when there is no such user.
perms_of() { # username
    echo 'echo ($u = UserQuery::create()->findOneByUsername("'"$1"'")) ? json_encode($u->getPermissions()) : "nao existe";'
}

# A user's active roles, "role@type:id", or "nao existe" when there is no
# such user. Since BAJAAPP-76 that is what the user pages change.
roles_of() { # username
    echo '$u = UserQuery::create()->findOneByUsername("'"$1"'"); if (!$u) { echo "nao existe"; return; }
          $s = \Propel\Runtime\Propel::getConnection()->prepare("SELECT CONCAT(r.code, \"@\", g.scope_type, \":\", g.scope_id) FROM user_role g JOIN role r ON r.role_id = g.role_id WHERE g.user_id = ? AND g.revoked_at IS NULL ORDER BY 1");
          $s->execute([$u->getUserId()]); echo json_encode($s->fetchAll(PDO::FETCH_COLUMN));'
}

# --- admin_usuarios.php: "Adicionar usuário" ----------------------------------
# Creates a user holding nothing yet. Before: orientador1 does not exist.
# After a real submit: it exists, with no roles ("[]").
form_case "admin_usuarios.php: Adicionar usuário" "$SID_ADM" \
    "/$EVT/admin_usuarios.php" "/$EVT/admin_usuarios.php?act=create" \
    "$(roles_of orientador1)" \
    "username=orientador1"

# --- admin_users.php: "Papéis do usuário" -------------------------------------
# The per-event grid is read only since BAJAAPP-76; its form only creates
# the row, then opens the user's role page.
form_case "admin_users.php: Papéis do usuário" "$SID_ADM" \
    "/$EVT/admin_users.php" "/$EVT/admin_users.php?act=create" \
    "$(roles_of orientador2)" \
    "username=orientador2"

# A user for the role page below to change: holds nothing yet.
php_in_app '
    $u = new \Baja\Model\User();
    $u->setUsername("ZZCsrfAlvo");
    $u->save();
    $u->setForumUserId(800000 + $u->getUserId())->save();
' >/dev/null
ALVO_ID=$(php_in_app 'echo UserQuery::create()->findOneByUsername("ZZCsrfAlvo")->getUserId();')

# --- admin_usuario.php: "Dar papel" -------------------------------------------
# Gives ZZCsrfAlvo the judge role on prova ZZA of 28SU, through RoleGranting.
# The end date is left to the RBAC core; 28SU must have a data_fim
# (fixture.sql) or the grant is refused and nothing changes.
form_case "admin_usuario.php: Dar papel" "$SID_ADM" \
    "/$EVT/admin_usuario.php?id=$ALVO_ID" "/$EVT/admin_usuario.php?id=$ALVO_ID&act=grant" \
    "$(roles_of ZZCsrfAlvo)" \
    "role=judge" "nodes[]=prova:$EVT/ZZA" "valid_until="

# --- admin_usuario.php: "Remover" ---------------------------------------------
# Takes that grant away again.
GRANT_ID=$(php_in_app '$s = \Propel\Runtime\Propel::getConnection()->prepare("SELECT grant_id FROM user_role WHERE user_id = ? AND revoked_at IS NULL"); $s->execute(['"$ALVO_ID"']); echo $s->fetchColumn();')
form_case "admin_usuario.php: Remover" "$SID_ADM" \
    "/$EVT/admin_usuario.php?id=$ALVO_ID" "/$EVT/admin_usuario.php?id=$ALVO_ID&act=revoke" \
    "$(roles_of ZZCsrfAlvo)" \
    "grant_id=$GRANT_ID"

# --- admin_fila_acesso.php: "Conceder acessos" --------------------------------
# One pasted line, "orientador1, 7": the queue (fila) 1 of 28SU for team 7.
# The page would create the user if they were not one yet.
form_case "admin_fila_acesso.php: Conceder acessos" "$SID_ADM" \
    "/$EVT/admin_fila_acesso.php" "/$EVT/admin_fila_acesso.php?act=grant" \
    "$(perms_of orientador1)" \
    "evento=$EVT" "fila=1" "lista=orientador1, 7"

# --- admin_fila_acesso.php: "Remover acessos" ---------------------------------
# Takes fila 1 of 28SU away from every user. orientador1 had only that, so a
# real submit leaves it with nothing ("[]"); the row itself stays since
# BAJAAPP-76. Only 28SU codes match, so no real user of the dev database is
# touched.
form_case "admin_fila_acesso.php: Remover acessos" "$SID_ADM" \
    "/$EVT/admin_fila_acesso.php" "/$EVT/admin_fila_acesso.php?act=revoke" \
    "$(perms_of orientador1)" \
    "rm_evento=$EVT" "rm_fila=1"

