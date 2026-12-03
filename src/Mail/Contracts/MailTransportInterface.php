<?php

namespace App\Mail\Contracts;

use App\Mail\MailMessage;
use App\Mail\MailResult;

/**
 * How a letter leaves the shop. The core has one built-in transport (PHPMailer: SMTP or the log file);
 * a module can register more (an HTTP API, a queue) in App\Mail\MailTransportRegistry. The transport never throws for a delivery
 * problem: it answers with a MailResult. The recipient address is already checked when send() is called.
 */
interface MailTransportInterface
{
    public function send(MailMessage $message): MailResult;
}
