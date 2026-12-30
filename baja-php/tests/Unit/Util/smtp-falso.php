<?php
/**
 * A mail server that accepts nothing for real: MailerTest talks to it.
 *
 *     php smtp-falso.php '{"RCPT": "550 No such user"}'
 *
 * Prints the port it is on. Then answers one connection: "250 OK" to
 * everything, except to the commands given, where null hangs up instead.
 * An answer that begins with "421" also hangs up, as real servers do.
 * "FIM" is the end of the message. At the end, prints the message received.
 */
$respostas = json_decode($argv[1], true);
$servidor = stream_socket_server('tcp://127.0.0.1:0');
echo explode(':', stream_socket_get_name($servidor, false))[1], "\n";
$c = stream_socket_accept($servidor, 10);
fwrite($c, "220 falso\r\n");
$mensagem = '';
while (($linha = fgets($c)) !== false) {
    $comando = strtoupper(substr($linha, 0, 4));
    if ($comando === 'DATA' && !array_key_exists('DATA', $respostas)) {
        fwrite($c, "354 go\r\n");
        while (($linha = fgets($c)) !== false && $linha !== ".\r\n") {
            $mensagem .= $linha;
        }
        $comando = 'FIM';
    }
    $resposta = array_key_exists($comando, $respostas) ? $respostas[$comando] : '250 OK';
    if ($resposta === null) {
        break;
    }
    fwrite($c, "$resposta\r\n");
    if (str_starts_with($resposta, '421')) {
        break;
    }
}
echo $mensagem;
