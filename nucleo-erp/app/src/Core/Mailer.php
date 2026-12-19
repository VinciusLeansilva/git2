<?php

declare(strict_types=1);

namespace Erp\Core;

use PHPMailer\PHPMailer\Exception as MailException;
use PHPMailer\PHPMailer\PHPMailer;
use Throwable;

/**
 * Fila de e-mails: grava na tabela email_queue e envia depois (fim da requisição ou cron).
 */
final class Mailer
{
    public static bool $pendingThisRequest = false;

    public static function queue(string $to, ?string $toName, string $subject, string $html, string $kind = '', ?string $sendAfter = null): int
    {
        if (!Validator::email($to)) {
            return 0;
        }
        self::$pendingThisRequest = true;
        return DB::insert('email_queue', [
            'to_email' => $to,
            'to_name' => $toName !== null ? mb_substr($toName, 0, 120) : null,
            'subject' => mb_substr($subject, 0, 255),
            'html' => $html,
            'text_body' => Str::plain(str_replace(['</p>', '<br>', '</tr>', '</h1>', '</h2>'], "\n", $html)),
            'kind' => $kind !== '' ? $kind : null,
            'send_after' => $sendAfter ?? DB::now(),
        ]);
    }

    /** Renderiza um template de e-mail (views/emails) e coloca na fila. */
    public static function template(string $template, array $data, string $to, ?string $toName, string $subject, string $kind = '', ?string $sendAfter = null): int
    {
        $html = View::render('emails/' . $template, $data + ['subject' => $subject]);
        return self::queue($to, $toName, $subject, $html, $kind !== '' ? $kind : $template, $sendAfter);
    }

    public static function processQueue(int $limit = 40): int
    {
        $got = (int) DB::val("SELECT GET_LOCK('erp_mailer', 0)");
        if ($got !== 1) {
            return 0;
        }
        $sent = 0;
        try {
            $rows = DB::all(
                "SELECT * FROM email_queue WHERE status = 'queued' AND send_after <= NOW() ORDER BY id LIMIT ?",
                [$limit]
            );
            foreach ($rows as $row) {
                try {
                    self::deliver($row);
                    DB::exec("UPDATE email_queue SET status = 'sent', sent_at = NOW(), attempts = attempts + 1, last_error = NULL WHERE id = ?", [$row['id']]);
                    $sent++;
                } catch (Throwable $e) {
                    $attempts = (int) $row['attempts'] + 1;
                    DB::exec(
                        'UPDATE email_queue SET attempts = ?, last_error = ?, status = ?, send_after = NOW() + INTERVAL ? MINUTE WHERE id = ?',
                        [$attempts, mb_substr($e->getMessage(), 0, 500), $attempts >= 5 ? 'failed' : 'queued', 5 * $attempts, $row['id']]
                    );
                    Logger::warning('Falha ao enviar e-mail', ['id' => $row['id'], 'error' => $e->getMessage()]);
                }
            }
        } finally {
            DB::val("SELECT RELEASE_LOCK('erp_mailer')");
        }
        return $sent;
    }

    /** @param array<string,mixed> $row */
    private static function deliver(array $row): void
    {
        $transport = (string) (App::config('mail.transport') ?: Settings::get('mail_transport', 'mail'));
        if ($transport === 'log') {
            $line = json_encode(['to' => $row['to_email'], 'subject' => $row['subject'], 'kind' => $row['kind'], 'at' => date('c')], JSON_UNESCAPED_UNICODE);
            file_put_contents(App::storagePath('logs/mail.log'), $line . "\n", FILE_APPEND | LOCK_EX);
            $dir = App::storagePath('logs/mail');
            if (!is_dir($dir)) {
                @mkdir($dir, 0775, true);
            }
            file_put_contents($dir . '/' . $row['id'] . '.html', (string) $row['html']);
            return;
        }

        $mail = new PHPMailer(true);
        $mail->CharSet = 'UTF-8';
        $mail->Encoding = 'base64';
        $fromEmail = Settings::get('mail_from') ?: (string) App::config('mail.from', '');
        if ($fromEmail === '') {
            $host = (string) parse_url(App::url(), PHP_URL_HOST);
            $fromEmail = 'nao-responda@' . preg_replace('/^(www|erp|sistema)\./', '', $host);
        }
        $fromName = Settings::get('mail_from_name') ?: Settings::appName();

        if ($transport === 'smtp') {
            $mail->isSMTP();
            $mail->Host = Settings::get('smtp_host');
            $mail->Port = Settings::int('smtp_port', 465);
            $mail->SMTPAuth = Settings::get('smtp_user') !== '';
            $mail->Username = Settings::get('smtp_user');
            $mail->Password = Settings::get('smtp_pass');
            $enc = Settings::get('smtp_encryption');
            $mail->SMTPSecure = $enc === 'tls' ? PHPMailer::ENCRYPTION_STARTTLS : ($enc === 'ssl' ? PHPMailer::ENCRYPTION_SMTPS : '');
            $mail->SMTPAutoTLS = $enc !== 'none';
            $mail->Timeout = 15;
        } else {
            $mail->isMail();
        }
        try {
            $mail->setFrom($fromEmail, $fromName);
            $reply = Settings::get('empresa_email');
            if ($reply !== '' && Validator::email($reply)) {
                $mail->addReplyTo($reply, $fromName);
            }
            $mail->addAddress((string) $row['to_email'], (string) ($row['to_name'] ?? ''));
            $mail->isHTML(true);
            $mail->Subject = (string) $row['subject'];
            $mail->Body = (string) $row['html'];
            $mail->AltBody = (string) ($row['text_body'] ?? '');
            $mail->send();
        } catch (MailException $e) {
            throw new \RuntimeException($mail->ErrorInfo ?: $e->getMessage(), 0, $e);
        }
    }
}
