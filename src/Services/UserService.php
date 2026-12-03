<?php

namespace App\Services;

use App\Models\User;
use App\Models\UserRole;
use CoreCommerce\Core\Database\Connection;
use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\TransactionManager;

class UserService
{
    public const ROLE_ADMIN = 'admin';
    public const ROLE_CUSTOMER = 'customer';

    public const NAME_MIN = 3;
    public const NAME_MAX = 100;
    public const EMAIL_MAX = 255;
    public const PASSWORD_MIN = 6;
    private const PASSWORD_MAX_BYTES = 72;
    private const PASSWORD_INPUT_LIMIT = 1024;

    // Serializes registrations, so that "the first user becomes admin" cannot be won by two requests at once.
    /** True when the last attempt() had a correct password but the account is blocked (the login page then says so). */
    private bool $lastAttemptBlocked = false;

    private const LOCK_NAME = 'corecommerce_user_registration';
    private const LOCK_TIMEOUT = 10;

    // Verified against when the email is unknown, so the response time does not reveal registered emails.
    private const DUMMY_HASH = '$2y$10$8Jjlq6Sc5aHsH2c/mOXm9eYaspf98ZvzQoiNFHKUOQfZQovrJigaa';

    /**
     * @return array{user: ?array, errors: array<string,string>} errors are translation keys indexed by field
     *         (name, email, password, password_confirmation; '_form' for general errors)
     */
    public function register(array $input): array
    {
        $name = $this->text($input['name'] ?? null);
        $email = strtolower($this->text($input['email'] ?? null));
        $password = is_string($input['password'] ?? null) ? $input['password'] : '';
        $confirmation = is_string($input['password_confirmation'] ?? null) ? $input['password_confirmation'] : '';

        $errors = $this->validateRegistration($name, $email, $password, $confirmation);

        if ($errors !== []) {
            return ['user' => null, 'errors' => $errors];
        }

        $pdo = Connection::getInstance();
        $statement = $pdo->prepare('SELECT GET_LOCK(?, ?)');
        $statement->execute([self::LOCK_NAME, self::LOCK_TIMEOUT]);

        if ((int) $statement->fetchColumn() !== 1) {
            return ['user' => null, 'errors' => ['_form' => 'error_generic']];
        }

        $statement->closeCursor();

        try {
            $result = TransactionManager::transaction(function () use ($name, $email, $password) {
                if (User::where('email', '=', $email)->first() !== null) {
                    return ['user' => null, 'errors' => ['email' => 'error_email_taken']];
                }

                $isFirstUser = User::where('id', '>', 0)->count() === 0;
                $role = $isFirstUser ? self::ROLE_ADMIN : self::ROLE_CUSTOMER;

                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'password' => Auth::hashPassword($password),
                ]);

                $this->logRegistration((int) $user->id);

                UserRole::create([
                    'user_id' => (int) $user->id,
                    'role' => $role,
                ]);

                return ['user' => $this->sessionUser($user, [$role]), 'errors' => []];
            });

            if ($result['user'] !== null) {
                \App\Users\UserEvents::registered((int) $result['user']['id'], $email, $input);
            }

            return $result;
        } catch (\RuntimeException $e) {
            if ($this->isDuplicateEntry($e)) {
                return ['user' => null, 'errors' => ['email' => 'error_email_taken']];
            }

            throw $e;
        } finally {
            $pdo->prepare('SELECT RELEASE_LOCK(?)')->execute([self::LOCK_NAME]);
        }
    }

    public function attempt(string $email, string $password): ?array
    {
        $email = strtolower(trim($email));

        $user = ($email !== '' && strlen($email) <= self::EMAIL_MAX)
            ? User::where('email', '=', $email)->first()
            : null;

        if (strlen($password) > self::PASSWORD_INPUT_LIMIT) {
            return null;
        }

        $hash = $user !== null ? (string) $user->password : self::DUMMY_HASH;
        $valid = password_verify($password, $hash);

        $this->lastAttemptBlocked = false;

        if ($user === null || !$valid) {
            return null;
        }

        if ((int) $user->is_blocked === 1) {
            $this->lastAttemptBlocked = true;

            return null;
        }

        if (Auth::needsRehash($hash)) {
            $user->password = Auth::hashPassword($password);
            $user->save();
        }

        return $this->sessionUser($user);
    }

    public function lastAttemptBlocked(): bool
    {
        return $this->lastAttemptBlocked;
    }

    /**
     * Account for a person who signed in with an external provider (Google, Facebook): always a customer, never the first-user admin.
     * The password is a random one nobody knows: the person signs in through the provider, or sets a password with "Forgot password".
     * Returns null when the email is already taken (the caller then looks the account up).
     */
    public function registerExternal(string $name, string $email): ?array
    {
        $email = strtolower(trim($email));
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? $name);

        if (mb_strlen($name) < self::NAME_MIN) {
            $name = mb_substr(strstr($email, '@', true) ?: '', 0, self::NAME_MAX);
        }

        if (mb_strlen($name) < self::NAME_MIN) {
            $name = str_pad($name, self::NAME_MIN, '_');
        }

        $name = mb_substr($name, 0, self::NAME_MAX);

        if (self::emailError($email) !== null) {
            return null;
        }

        try {
            $result = TransactionManager::transaction(function () use ($name, $email) {
                if (User::where('email', '=', $email)->first() !== null) {
                    return null;
                }

                $user = User::create([
                    'name' => $name,
                    'email' => $email,
                    'password' => Auth::hashPassword(bin2hex(random_bytes(24))),
                ]);
                $this->logRegistration((int) $user->id);
                UserRole::create(['user_id' => (int) $user->id, 'role' => self::ROLE_CUSTOMER]);

                return $this->sessionUser($user, [self::ROLE_CUSTOMER]);
            });
        } catch (\RuntimeException $e) {
            if ($this->isDuplicateEntry($e)) {
                return null;
            }

            throw $e;
        }

        if ($result !== null) {
            \App\Users\UserEvents::registered((int) $result['id'], $email, []);
        }

        return $result;
    }

    /** @return array{id:int,blocked:bool}|null */
    public function findByEmail(string $email): ?array
    {
        $user = User::where('email', '=', strtolower(trim($email)))->first();

        return $user === null ? null : ['id' => (int) $user->id, 'blocked' => (int) $user->is_blocked === 1];
    }

    public function isBlocked(int $id): bool
    {
        $user = User::find($id);

        return $user !== null && (int) $user->is_blocked === 1;
    }

    /**
     * Current state of a logged-in user, read from the database (roles are not trusted from the session).
     * Returns null when the user no longer exists.
     */
    public function findSessionUser(int $id): ?array
    {
        $user = $id > 0 ? User::find($id) : null;

        // A blocked user is logged out on the next request.
        return $user === null || (int) $user->is_blocked === 1 ? null : $this->sessionUser($user);
    }

    /**
     * @return array<string,string> translation keys indexed by field
     */
    private function validateRegistration(string $name, string $email, string $password, string $confirmation): array
    {
        $errors = [];

        if ($name === '') {
            $errors['name'] = 'error_name_required';
        } elseif (!mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $name)) {
            $errors['name'] = 'error_name_invalid';
        } elseif (mb_strlen($name) < self::NAME_MIN) {
            $errors['name'] = 'error_name_short';
        } elseif (mb_strlen($name) > self::NAME_MAX) {
            $errors['name'] = 'error_name_too_long';
        }

        $emailError = self::emailError($email);

        if ($emailError !== null) {
            $errors['email'] = $emailError;
        }

        $passwordError = self::passwordError($password);

        if ($passwordError !== null) {
            $errors['password'] = $passwordError;
        } elseif (!hash_equals($password, $confirmation)) {
            $errors['password_confirmation'] = 'error_password_mismatch';
        }

        return $errors;
    }

    /**
     * Translation key of the problem with the email, or null when it is a valid address.
     */
    public static function emailError(string $email): ?string
    {
        if ($email === '') {
            return 'error_email_required';
        }

        $domain = substr(strrchr($email, '@') ?: '', 1);

        if (
            strlen($email) > self::EMAIL_MAX
            || !filter_var($email, FILTER_VALIDATE_EMAIL)
            || !str_contains($domain, '.')
        ) {
            return 'error_email_invalid';
        }

        return null;
    }

    /**
     * Registration password rules: 6+ characters, letters and digits only, at most 72 bytes (bcrypt limit).
     */
    public static function passwordError(string $password): ?string
    {
        if ($password === '') {
            return 'error_password_required';
        }

        if (!mb_check_encoding($password, 'UTF-8') || !preg_match('/^[\p{L}\p{N}]+$/u', $password)) {
            return 'error_password_chars';
        }

        if (mb_strlen($password) < self::PASSWORD_MIN) {
            return 'error_password_short';
        }

        if (strlen($password) > self::PASSWORD_MAX_BYTES) {
            return 'error_password_long';
        }

        return null;
    }

    private function logRegistration(int $userId): void
    {
        try {
            Connection::getInstance()->prepare('INSERT INTO ' . Connection::getQuotedTableName('user_activity') . ' (user_id, message, params) VALUES (?, ?, ?)')
                ->execute([$userId, 'activity_registered', '[]']);
        } catch (\Throwable $e) {
            // The log table comes with a migration; registration must not depend on it.
        }
    }

    private function sessionUser(User $user, ?array $roles = null): array
    {
        return [
            'id' => (int) $user->id,
            'name' => (string) $user->name,
            'email' => (string) $user->email,
            'roles' => $roles ?? $this->rolesFor((int) $user->id),
        ];
    }

    private function rolesFor(int $userId): array
    {
        return array_map(
            fn ($userRole) => (string) $userRole->role,
            UserRole::where('user_id', '=', $userId)->get()
        );
    }

    private function text(mixed $value): string
    {
        return is_string($value) ? trim($value) : '';
    }

    private function isDuplicateEntry(\RuntimeException $e): bool
    {
        $previous = $e->getPrevious();

        return $previous instanceof \PDOException && (int) ($previous->errorInfo[1] ?? 0) === 1062;
    }
}
