<?php
declare(strict_types=1);

namespace Baja\Util;

use PHPMailer\PHPMailer\SMTP;

/**
 * PHPMailer's conversation with the relay, which also remembers what was
 * refused, and at which step. PHPMailer forgets it when it says goodbye.
 */
final class ConversaSmtp extends SMTP
{
    /** @var array{comando: string, codigo: int, detalhado: string}|null */
    private ?array $recusa = null;

    /**
     * @return array{comando: string, codigo: int, detalhado: string}|null comando: "MAIL FROM", "RCPT TO", "DATA",
     *         "DATA END" (the end of the message)...; codigo: 550, or 0 when nobody answered; detalhado: "5.4.5", or ''
     */
    public function recusa(): ?array
    {
        return $this->recusa;
    }

    /** PHPMailer calls this after each command: with the error, or with '' when it went well. */
    protected function setError($message, $detail = '', $smtp_code = '', $smtp_code_ex = '')
    {
        parent::setError($message, $detail, $smtp_code, $smtp_code_ex);
        if (preg_match('/^(Called )?(RSET|QUIT)\b/', $message) === 1) {
            return; // The goodbye. A relay that hangs up after a refusal makes this fail too.
        }
        $this->recusa = $message === '' ? null : [
            'comando' => (string) preg_replace('/ command failed$/', '', $message),
            'codigo' => (int) $smtp_code,
            'detalhado' => (string) $smtp_code_ex,
        ];
    }
}
