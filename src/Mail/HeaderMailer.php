<?php

namespace App\Mail;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * PHPMailer that can add a header exactly as given. The normal addCustomHeader() turns a long value into an "encoded word",
 * which mail programs do not decode in List-Unsubscribe (the unsubscribe button would not work). Names and values are
 * checked by MailMessage::safeHeaders() before they get here.
 */
final class HeaderMailer extends PHPMailer
{
    /** @var array<string,string> */
    private array $rawHeaders = [];

    public function addRawHeader(string $name, string $value): void
    {
        $this->rawHeaders[$name] = $value;
    }

    public function createHeader()
    {
        $result = parent::createHeader();

        foreach ($this->rawHeaders as $name => $value) {
            $result .= $name . ': ' . $value . static::$LE;
        }

        return $result;
    }
}
