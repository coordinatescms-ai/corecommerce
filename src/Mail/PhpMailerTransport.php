<?php

namespace App\Mail;

use App\Mail\Contracts\MailTransportInterface;
use App\Services\MailSettingsService;
use CoreCommerce\Core\Application;
use PHPMailer\PHPMailer\Exception as PHPMailerException;
use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\SMTP;

/**
 * The built-in transport: PHPMailer over SMTP, or the log file (storage/logs/mail.log). The settings come from MailSettingsService::resolve():
 * the database first, .env when the database has none. It never throws for a delivery problem.
 * The server certificate is always verified; MAIL_CAFILE in .env may name an extra CA bundle (corporate or test CA).
 * Encryption is exactly what the settings say: "none" never upgrades to TLS by itself.
 */
final class PhpMailerTransport implements MailTransportInterface
{
    /** The last 4xx/5xx answer of the SMTP server in the current attempt (never contains credentials). */
    private string $serverError = '';

    public const TIMEOUT = 10;

    public function __construct(private MailSettingsService $settings)
    {
    }

    public function send(MailMessage $message): MailResult
    {
        $only = $message->only;
        $config = $this->settings->resolve($only);

        if ($config === null) {
            return new MailResult(false, $only === MailSettingsService::SOURCE_DATABASE ? 'error_mail_db_not_set' : 'error_mail_not_configured', $only, null);
        }

        return $this->deliver($config, $message);
    }

    /** Sends with exactly these settings (a module can pass its own, e.g. the log file). */
    public function deliver(MailConfig $config, MailMessage $message): MailResult
    {
        $to = $message->to;
        $source = $config->source;
        $via = $config->describe();

        if ($config->fromAddress === '') {
            return new MailResult(false, 'error_mail_no_sender', $source, $via);
        }

        $error = null;
        $this->serverError = '';
        $mail = $this->build($config);

        try {
            $mail->setFrom($config->fromAddress, $this->line($config->fromName), false);
            $mail->addAddress($to);
            $mail->Subject = $this->line($message->subject);

            foreach ($message->safeHeaders() as $name => $value) {
                $mail->addRawHeader($name, $value);
            }

            if ($message->html !== null) {
                $mail->isHTML(true);
                $mail->Body = $message->html;
                $mail->AltBody = $message->text;
            } else {
                $mail->isHTML(false);
                $mail->Body = $message->text;
            }

            if ($config->mailer === 'log') {
                $mail->preSend();
                $this->log($mail->getSentMIMEMessage());
            } else {
                $mail->send();
            }
        } catch (PHPMailerException $e) {
            $error = $this->describe($mail, $e, $config);
            error_log('Mail to ' . preg_replace('/[^\w@.+-]/', '', $to) . ' via ' . $via . ' failed: ' . $error);
        } catch (\RuntimeException $e) {
            $error = $e->getMessage();
        }

        return new MailResult($error === null, $error, $source, $via);
    }

    private function build(MailConfig $config): PHPMailer
    {
        $mail = new HeaderMailer(true);
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->XMailer = ' ';
        $mail->SMTPDebug = 0;
        $mail->Timeout = self::TIMEOUT;

        try {
            $locale = (string) Application::getInstance()->make('locale')->getLocale();
            $mail->setLanguage(preg_match('/^[a-z]{2}/', $locale) ? substr($locale, 0, 2) : 'en');
        } catch (\Throwable $e) {
            // English messages when the locale is not known (command line).
        }

        $domain = substr(strrchr($config->fromAddress, '@') ?: '', 1);

        if ($domain !== '' && preg_match('/^[A-Za-z0-9.-]+$/', $domain)) {
            $mail->Hostname = $domain;
        }

        if ($config->mailer === 'log') {
            $mail->isMail();

            return $mail;
        }

        $mail->isSMTP();
        $mail->Host = $config->host;
        $mail->Port = $config->port;
        $mail->SMTPAuth = $config->username !== '';
        $mail->Username = $config->username;
        $mail->Password = $config->password;
        $mail->SMTPAutoTLS = false;
        $mail->SMTPDebug = SMTP::DEBUG_SERVER;
        $mail->Debugoutput = function (string $line): void {
            if (preg_match('/SERVER -> CLIENT:\s*([45]\d\d[ -].*)$/m', $line, $m) === 1) {
                $this->serverError = trim($m[1]);
            }
        };
        $mail->SMTPSecure = match ($config->encryption) {
            'tls' => PHPMailer::ENCRYPTION_STARTTLS,
            'ssl' => PHPMailer::ENCRYPTION_SMTPS,
            default => '',
        };

        $ssl = ['verify_peer' => true, 'verify_peer_name' => true, 'allow_self_signed' => false];
        $caFile = $_ENV['MAIL_CAFILE'] ?? getenv('MAIL_CAFILE');

        if (is_string($caFile) && $caFile !== '' && is_file($caFile)) {
            $ssl['cafile'] = $caFile;
        }

        $mail->SMTPOptions = ['ssl' => $ssl];

        return $mail;
    }

    /** What went wrong, with the answer of the server when there is one; the password is never included. */
    private function describe(PHPMailer $mail, PHPMailerException $e, MailConfig $config): string
    {
        $text = $e->getMessage();

        $answer = trim(preg_replace('/^(\d{3})-/', '$1 ', $this->serverError) ?? '');

        if ($answer !== '' && !str_contains($text, $answer)) {
            $text .= ' ' . $answer;
        }

        if ($config->password !== '') {
            $text = str_replace([$config->password, base64_encode($config->password)], '***', $text);
        }

        return mb_substr(trim(preg_replace('/\s+/', ' ', preg_replace('/[^\P{C}\n]+/u', '', $text) ?? '') ?? ''), 0, 400);
    }

    /** A header value on one line (PHPMailer strips line breaks too; this keeps the stored text clean). */
    private function line(string $value): string
    {
        return trim(preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value) ?? '');
    }

    private function log(string $raw): void
    {
        $dir = STORAGE_PATH . DIRECTORY_SEPARATOR . 'logs';

        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('Cannot write the mail log.');
        }

        file_put_contents($dir . DIRECTORY_SEPARATOR . 'mail.log', '[' . date('Y-m-d H:i:s') . "]\n" . $raw . "\n\n", FILE_APPEND | LOCK_EX);
    }
}
