<?php

declare(strict_types=1);

namespace TechNest\Checkout;

use RuntimeException;
use TechNest\Cart\Cart;
use TechNest\Cart\CartPricer;
use TechNest\Catalog\ProductRepository;
use TechNest\Database\Database;
use TechNest\Database\Migrator;
use TechNest\Http\HttpException;
use TechNest\Order\OrderRepository;
use TechNest\Security\ArraySession;
use TechNest\Support\Clock;
use TechNest\User\UserRepository;
use Throwable;

final class LastUnitRace
{
    public const TTL = 600;
    public const PRODUCT = 'Wireless mouse';
    public const STARTING_STOCK = 1;

    private readonly string $directory;

    public function __construct(
        private readonly string $root,
        private readonly Clock $clock,
        ?string $directory = null,
    ) {
        $this->directory = $directory ?? $root . '/var/last-unit';
    }

    public function create(int $now): string
    {
        return $this->locked(LOCK_EX, function () use ($now): string {
            $count = 0;
            foreach (glob($this->directory . '/*.sqlite') ?: [] as $path) {
                if (preg_match('/^([0-9]+)-[0-9a-f]{32}\.sqlite$/D', basename($path), $match) !== 1) {
                    continue;
                }
                if ((int) $match[1] <= $now - self::TTL) {
                    // No buyers can hold an open database while this lock is exclusive.
                    if (!$this->remove($path)) {
                        throw new RuntimeException('Could not expire a demo race.');
                    }
                    continue;
                }
                ++$count;
            }
            if ($count >= 50) {
                throw new HttpException(429, 'The demo is full. Try again in a few minutes.');
            }

            $id = bin2hex(random_bytes(16));
            $path = $this->path($id, $now);
            $file = fopen($path, 'xb');
            if ($file === false) {
                throw new RuntimeException('Could not reserve a demo database.');
            }
            fclose($file);
            try {
                $this->seed($path);
            } catch (Throwable $error) {
                $this->remove($path);

                throw $error;
            }

            return $id;
        });
    }

    /** @return array{buyer: string, order: int|null, message: string, stock: int} */
    public function buy(string $id, int $created, string $buyer): array
    {
        if (!in_array($buyer, ['a', 'b'], true)) {
            throw HttpException::notFound();
        }

        return $this->locked(LOCK_SH, function () use ($id, $created, $buyer): array {
            $path = $this->path($id, $created);
            if ($created <= $this->clock->now()->getTimestamp() - self::TTL || !is_file($path) || is_link($path)) {
                throw HttpException::notFound('This race has expired. Restock to try again.');
            }
            $db = Database::sqlite($path);
            $users = new UserRepository($db, $this->clock);
            $customer = $users->find($buyer === 'a' ? 1 : 2) ?? throw new RuntimeException('Demo buyer is missing.');
            $pricer = new CartPricer(new ProductRepository($db, $this->clock), new PriceCalculator());
            $checkout = new CheckoutService($db, $pricer, new OrderRepository($db), $this->clock);
            $cart = new Cart(new ArraySession());
            $cart->add(1, [], 1);

            $order = null;
            try {
                $order = $checkout->placeOrder($customer, $cart, new ShippingAddress(
                    $customer->username,
                    '1 Demo Lane',
                    'Demo City',
                    'ON',
                    'A1A 1A1',
                ));
                $message = 'Order #' . $order . ' placed.';
            } catch (CheckoutException $error) {
                $message = $error->getMessage();
            }

            return [
                'buyer' => $buyer,
                'order' => $order,
                'message' => $message,
                'stock' => $db->fetchInt('SELECT stock FROM products WHERE id = 1'),
            ];
        });
    }

    private function seed(string $path): void
    {
        // Opened here so the connection is closed before a failed file is removed.
        $db = Database::sqlite($path);
        (new Migrator($db, $this->root . '/database/migrations', $this->clock))->migrate();
        $users = new UserRepository($db, $this->clock);
        $users->create('Buyer A', 'buyer-a@example.invalid', '!');
        $users->create('Buyer B', 'buyer-b@example.invalid', '!');
        $category = $db->insert('INSERT INTO categories (slug, name) VALUES (?, ?)', ['demo', 'Demo']);
        (new ProductRepository($db, $this->clock))->create([
            'category_id' => $category,
            'slug' => 'last-unit',
            'name' => self::PRODUCT,
            'description' => 'Synthetic product for the checkout demonstration.',
            'image' => 'logitech-mx-master-3s.svg',
            'price_cents' => 0,
            'stock' => self::STARTING_STOCK,
            'is_featured' => false,
        ]);
    }

    /** Deletes a race and its SQLite side files; false if any of them stayed. */
    private function remove(string $path): bool
    {
        $removed = true;
        foreach (['-journal', '-wal', '-shm', ''] as $suffix) {
            if (is_file($path . $suffix) && !@unlink($path . $suffix)) {
                $removed = false;
            }
        }

        return $removed;
    }

    private function path(string $id, int $created): string
    {
        if (preg_match('/^[0-9a-f]{32}$/D', $id) !== 1) {
            throw HttpException::notFound();
        }

        return $this->directory . '/' . $created . '-' . $id . '.sqlite';
    }

    /**
     * @template T
     * @param LOCK_SH|LOCK_EX $mode
     * @param callable(): T $work
     * @return T
     */
    private function locked(int $mode, callable $work): mixed
    {
        if ((!is_dir($this->directory) && !@mkdir($this->directory, 0700) && !is_dir($this->directory))
            || is_link($this->directory)) {
            throw new RuntimeException('Could not open the demo directory.');
        }
        $lockPath = $this->directory . '/races.lock';
        if (is_link($lockPath)) {
            throw new RuntimeException('Invalid demo lock.');
        }
        $lock = fopen($lockPath, 'c');
        if ($lock === false) {
            throw new RuntimeException('Could not open the demo lock.');
        }
        try {
            if (!flock($lock, $mode)) {
                throw new RuntimeException('Could not lock the demo directory.');
            }

            return $work();
        } finally {
            fclose($lock);
        }
    }
}
