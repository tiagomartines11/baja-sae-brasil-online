<?php
declare(strict_types=1);

/**
 * Prints the e-mails of the test stack that were not printed yet: the
 * volunteers' and the forum's. `stack.sh emails` runs it, after sending the
 * queue. The e-mails are in Mailpit, which keeps everything and delivers
 * nothing; reading one there marks it as read.
 */

const MAILBOX = 'http://mailpit:8025/api/v1';

if (PHP_SAPI !== 'cli' || getenv('BAJA_APP_STACK') !== '1') {
    fwrite(STDERR, "Only for the test stack (stack.sh).\n");
    exit(2);
}

$read = static function (string $path): array {
    $answer = file_get_contents(MAILBOX . $path);
    return $answer === false ? exit("Mailpit did not answer.\n") : json_decode($answer, true, 32, JSON_THROW_ON_ERROR);
};

$new = $read('/search?limit=200&query=' . rawurlencode('is:unread'))['messages'];
foreach (array_reverse($new) as ['ID' => $id]) {
    $email = $read("/message/$id");
    echo str_repeat('-', 72), "\nTo:      ", implode(', ', array_column($email['To'], 'Address')), "\nSubject: {$email['Subject']}\n\n", trim($email['Text']), "\n\n";
}
echo count($new) === 0 ? "No new e-mail.\n" : count($new) . " new e-mail(s).\n";
