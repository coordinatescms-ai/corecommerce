<?php

namespace App\Services;

use CoreCommerce\Core\Application;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\TransactionManager;
use CoreCommerce\Core\Security\Auth;

/**
 * "Forgot password" by e-mail.
 *
 * - The answer to a request never tells whether the address is registered (no account enumeration).
 * - The link carries a random 256-bit token; only its SHA-256 hash is stored, it lives TTL_MINUTES and works once.
 * - The link is built from APP_URL, never from the Host header (that header can be forged).
 * - Requests are throttled per address+IP and per IP; one address gets at most one letter per MIN_GAP_SECONDS,
 *   so nobody can use the form to flood somebody's mailbox.
 * - A new password removes every pending link of the user and every "remember me" token (other devices are logged out).
 * - Blocked accounts get no link.
 */
class PasswordResetService
{
    public const TTL_MINUTES = 60;
    public const MIN_GAP_SECONDS = 60;

    public function __construct(
        private LoginThrottle $throttle,
        private Mailer $mailer,
        private RememberTokenService $remember,
        private UserAdminService $admin,
    ) {
    }

    /**
     * @return array{status:string} status: sent (shown for known and unknown addresses alike) | invalid | throttled
     *         and "retryAfter" for throttled
     */
    public function request(string $email, string $ip): array
    {
        $email = strtolower(trim($email));

        if (UserService::emailError($email) !== null) {
            return ['status' => 'invalid'];
        }

        // Own key space: failed resets cannot lock a real login of the same address.
        $attempt = $this->throttle->hit('reset|' . $email, $ip);

        if (!$attempt['allowed']) {
            return ['status' => 'throttled', 'retryAfter' => $attempt['retryAfter']];
        }

        $pdo = Connection::getInstance();
        $users = Connection::getQuotedTableName('users');
        $statement = $pdo->prepare("SELECT id, name, email, is_blocked FROM {$users} WHERE email = ? LIMIT 1");
        $statement->execute([$email]);
        $user = $statement->fetch(\PDO::FETCH_ASSOC);

        if ($user !== false && (int) $user['is_blocked'] === 0) {
            $this->issueAndSend((int) $user['id'], (string) $user['name'], (string) $user['email']);
        }

        return ['status' => 'sent'];
    }

    /** True when the token belongs to a pending, not expired request. */
    public function isValid(string $token): bool
    {
        return $this->findUserId($token) !== null;
    }

    /**
     * @return array{ok:bool,errors:array<string,string>,params:array<string,array<string,int>>,status:int}
     */
    public function reset(string $token, string $password, string $confirmation): array
    {
        $errors = [];
        $params = [];
        $passwordError = UserService::passwordError($password);

        if ($passwordError !== null) {
            $errors['password'] = $passwordError;
            $params['password'] = ['min' => UserService::PASSWORD_MIN];
        } elseif ($password !== $confirmation) {
            $errors['password_confirmation'] = 'error_password_mismatch';
        }

        if ($errors !== []) {
            return ['ok' => false, 'errors' => $errors, 'params' => $params, 'status' => 422];
        }

        $userId = TransactionManager::transaction(function () use ($token, $password): ?int {
            $pdo = Connection::getInstance();
            $statement = $pdo->prepare('SELECT id, user_id FROM password_resets WHERE token_hash = ? AND expires_at > NOW() LIMIT 1 FOR UPDATE');
            $statement->execute([$this->hash($token)]);
            $row = $statement->fetch(\PDO::FETCH_ASSOC);

            if ($row === false) {
                return null;
            }

            $userId = (int) $row['user_id'];
            $users = Connection::getQuotedTableName('users');
            $pdo->prepare("UPDATE {$users} SET password = ? WHERE id = ? AND is_blocked = 0")->execute([Auth::hashPassword($password), $userId]);
            $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);

            return $userId;
        });

        if ($userId === null) {
            return ['ok' => false, 'errors' => ['_form' => 'error_reset_link_invalid'], 'params' => [], 'status' => 410];
        }

        $this->remember->revokeAll($userId);
        $this->admin->log($userId, 'activity_password_reset', [], null);

        return ['ok' => true, 'errors' => [], 'params' => [], 'status' => 200];
    }

    private function issueAndSend(int $userId, string $name, string $email): void
    {
        $pdo = Connection::getInstance();
        $pdo->exec('DELETE FROM password_resets WHERE expires_at < NOW()');

        $recent = $pdo->prepare('SELECT COUNT(*) FROM password_resets WHERE user_id = ? AND created_at > (NOW() - INTERVAL ' . (int) self::MIN_GAP_SECONDS . ' SECOND)');
        $recent->execute([$userId]);

        if ((int) $recent->fetchColumn() > 0) {
            return;
        }

        $token = bin2hex(random_bytes(32));
        $pdo->prepare('DELETE FROM password_resets WHERE user_id = ?')->execute([$userId]);
        $pdo->prepare('INSERT INTO password_resets (user_id, token_hash, expires_at) VALUES (?, ?, NOW() + INTERVAL ' . (int) self::TTL_MINUTES . ' MINUTE)')
            ->execute([$userId, $this->hash($token)]);

        $app = Application::getInstance();
        $translator = $app->make('translator');
        $base = rtrim((string) $app->getConfig('app.url'), '/');
        $store = (string) $app->make(\App\Support\StoreInfo::class)->getName();
        $link = $base . '/reset-password/' . $token;

        $result = $this->mailer->send(
            $email,
            $translator->trans('mail_reset_subject', ['store' => $store]),
            $translator->trans('mail_reset_body', ['name' => $name, 'store' => $store, 'link' => $link, 'minutes' => self::TTL_MINUTES]),
            null,
            null,
            false,
            \App\Mail\MailTemplateCatalog::PASSWORD_RESET,
            ['name' => $name, 'store' => $store, 'link' => $link, 'minutes' => self::TTL_MINUTES]
        );

        if (!$result['ok']) {
            // The visitor must not learn whether the address exists, so the failure goes to the log only (Mailer logged the details).
            error_log('Password reset mail for user #' . $userId . ' was not sent.');
        } else {
            $this->admin->log($userId, 'activity_password_reset_requested', [], null);
        }
    }

    private function findUserId(string $token): ?int
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            return null;
        }

        $statement = Connection::getInstance()->prepare('SELECT user_id FROM password_resets WHERE token_hash = ? AND expires_at > NOW() LIMIT 1');
        $statement->execute([$this->hash($token)]);
        $id = $statement->fetchColumn();

        return $id === false ? null : (int) $id;
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
