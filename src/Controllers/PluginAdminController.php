<?php

declare(strict_types=1);

namespace App\Controllers;

use CoreCommerce\Controllers\BaseController;
use CoreCommerce\Core\Security\Auth;

/**
 * The common part of the admin controllers of the plugins (they all sit behind the "admin" middleware):
 * how an admin page is shown and how an id from the address or the form is read.
 */
abstract class PluginAdminController extends BaseController
{
    /** An admin page: the layout needs the signed-in user. */
    protected function page(string $template, array $data): void
    {
        $this->view($template, ['user' => Auth::user()] + $data);
    }

    /** A positive id (up to 9 digits) or 0 when the value is not one. */
    protected function id(mixed $value): int
    {
        return is_string($value) && ctype_digit($value) && strlen($value) <= 9 ? (int) $value : 0;
    }

    protected function postedId(string $key = 'id'): int
    {
        return $this->id($this->request()->post->get($key));
    }
}
