<?php

namespace App\Wishlist;

use CoreCommerce\Core\Security\Auth;
use CoreCommerce\Core\Http\Session;

/**
 * Where the wishlist lives (same idea as the cart):
 *  - a guest: in the session only;
 *  - a logged-in buyer: in the database; the first time the session meets the buyer, the guest's list is MERGED into the saved one.
 * If the table is missing (migration not run) the shop keeps working with the session list.
 */
class WishlistStore
{
    private const LIST = 'wishlist';
    private const MARK = 'wishlist_sync';

    /** @var \Closure():?int */
    private \Closure $userId;
    private bool $degraded = false;
    /** @var int[]|null per-request copy */
    private ?array $memo = null;

    public function __construct(private WishlistRepository $repository, ?\Closure $userId = null)
    {
        $this->userId = $userId ?? static fn (): ?int => Auth::id();
    }

    /** @return int[] product ids, newest first */
    public function ids(): array
    {
        if ($this->memo !== null) {
            return $this->memo;
        }

        $this->session();
        $user = ($this->userId)();

        if ($user !== null && !$this->degraded) {
            try {
                $this->syncUser($user);

                return $this->memo = $this->repository->ids($user);
            } catch (\Throwable $e) {
                $this->degraded = true;
                error_log('The saved wishlist is not available, the session list is used: ' . $e->getMessage());
            }
        }

        return $this->memo = $this->sessionIds();
    }

    public function has(int $productId): bool
    {
        return in_array($productId, $this->ids(), true);
    }

    public function count(): int
    {
        return count($this->ids());
    }

    /** @return bool false when the list is full (or the product does not exist) */
    public function add(int $productId): bool
    {
        $this->ids();                       // makes sure the guest list is merged first
        $user = ($this->userId)();

        if ($user !== null && !$this->degraded) {
            try {
                $ok = $this->repository->add($user, $productId);
                $this->memo = null;

                return $ok;
            } catch (\Throwable $e) {
                $this->degraded = true;
                error_log('The saved wishlist is not available, the session list is used: ' . $e->getMessage());
            }
        }

        $list = $this->sessionIds();

        if (in_array($productId, $list, true)) {
            return true;
        }

        if (count($list) >= WishlistRepository::MAX_ITEMS) {
            return false;
        }

        array_unshift($list, $productId);
        $_SESSION[self::LIST] = $list;
        $this->memo = null;

        return true;
    }

    public function remove(int $productId): void
    {
        $this->ids();
        $user = ($this->userId)();

        if ($user !== null && !$this->degraded) {
            try {
                $this->repository->remove($user, $productId);
                $this->memo = null;

                return;
            } catch (\Throwable $e) {
                $this->degraded = true;
                error_log('The saved wishlist is not available, the session list is used: ' . $e->getMessage());
            }
        }

        $_SESSION[self::LIST] = array_values(array_filter($this->sessionIds(), static fn (int $id) => $id !== $productId));
        $this->memo = null;
    }

    private function syncUser(int $user): void
    {
        $mark = $_SESSION[self::MARK] ?? null;

        if (is_array($mark) && ($mark['user'] ?? null) === $user) {
            return;
        }

        // First time the session meets this buyer: the guest's products join the saved ones. A list that belonged to another buyer is not carried over.
        $guest = is_array($mark) ? [] : $this->sessionIds();

        if ($guest !== []) {
            $this->repository->merge($user, $guest);
        }

        $_SESSION[self::LIST] = [];
        $_SESSION[self::MARK] = ['user' => $user];
    }

    /** @return int[] */
    private function sessionIds(): array
    {
        $this->session();
        $out = [];

        foreach (is_array($_SESSION[self::LIST] ?? null) ? $_SESSION[self::LIST] : [] as $id) {
            if (is_int($id) && $id > 0 && !in_array($id, $out, true) && count($out) < WishlistRepository::MAX_ITEMS) {
                $out[] = $id;
            }
        }

        return $out;
    }

    private function session(): void
    {
        Session::start();
    }
}
