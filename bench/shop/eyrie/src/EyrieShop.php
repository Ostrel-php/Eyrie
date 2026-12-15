<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace App;

use App\Entity\Category;
use App\Entity\Customer;
use App\Entity\Order;
use App\Entity\OrderLine;
use App\Entity\Product;
use App\Entity\Review;
use Eyrie\Database;
use Eyrie\Exception\StaleEntityException;
use Shop\Conflict;
use Shop\Dto\BestSeller;
use Shop\Dto\CategoryItem;
use Shop\Dto\OrderDetail;
use Shop\Dto\OrderLineItem;
use Shop\Dto\OrderListItem;
use Shop\Dto\ProductDetail;
use Shop\Dto\ProductList;
use Shop\Dto\ProductListItem;
use Shop\Dto\ReviewItem;
use Shop\Dto\SalesByMonth;
use Shop\Dto\SalesByStatus;
use Shop\OrderStatus;
use Shop\Shop;

final readonly class EyrieShop implements Shop
{
    public function __construct(private Database $db)
    {
    }

    public function categories(): array
    {
        return $this->db->from(Category::class)
            ->orderBy(static fn (Category $c) => $c->name)
            ->select(fn (Category $c) => new CategoryItem($c->id, $c->name, $c->parent?->name, \count($c->products)))
            ->toList();
    }

    public function products(?int $category, ?string $search, ?int $maxPrice, int $page): ProductList
    {
        $products = $this->db->from(Product::class)->where(static fn (Product $p) => $p->active);
        if (null !== $category) {
            $products = $products->where(static fn (Product $p) => array_any($p->categories, static fn (Category $c) => $c->id === $category));
        }
        if (null !== $search) {
            $products = $products->where(static fn (Product $p) => str_contains(strtolower($p->name), $search));
        }
        if (null !== $maxPrice) {
            $products = $products->where(static fn (Product $p) => $p->price <= $maxPrice);
        }

        return new ProductList($products->count(), $products
            ->orderBy(static fn (Product $p) => $p->price)
            ->orderBy(static fn (Product $p) => $p->id)
            ->skip(($page - 1) * self::PER_PAGE)
            ->take(self::PER_PAGE)
            ->select(static fn (Product $p) => new ProductListItem($p->id, $p->name, $p->price, $p->stock, \count($p->reviews)))
            ->toList());
    }

    public function product(int $id): ?ProductDetail
    {
        $product = $this->db->from(Product::class)->where(static fn (Product $p) => $p->id === $id)->include(static fn (Product $p) => $p->categories)->first();
        if (null === $product) {
            return null;
        }
        $reviews = $this->db->from(Review::class)->where(static fn (Review $r) => $r->product->id === $id);

        return new ProductDetail(
            $product->id,
            $product->name,
            $product->description,
            $product->price,
            $product->stock,
            array_column($product->categories, 'name'),
            $reviews->average(static fn (Review $r) => $r->rating),
            $reviews
                ->orderByDescending(static fn (Review $r) => $r->createdAt)
                ->orderByDescending(static fn (Review $r) => $r->id)
                ->take(5)
                ->select(static fn (Review $r) => new ReviewItem($r->customer->name, $r->rating, $r->comment, $r->createdAt))
                ->toList(),
        );
    }

    public function order(int $id): ?OrderDetail
    {
        $order = $this->db->from(Order::class)
            ->where(static fn (Order $o) => $o->id === $id)
            ->include(static fn (Order $o) => $o->customer)
            ->include(static fn (Order $o) => $o->lines, static fn (OrderLine $l) => $l->product)
            ->first();

        return null === $order ? null : self::detail($order);
    }

    public function export(int $after): array
    {
        $last = $after + self::PER_EXPORT;

        return array_map(self::detail(...), $this->db->from(Order::class)
            ->where(static fn (Order $o) => $o->id > $after && $o->id <= $last)
            ->orderBy(static fn (Order $o) => $o->id)
            ->include(static fn (Order $o) => $o->customer)
            ->include(static fn (Order $o) => $o->lines, static fn (OrderLine $l) => $l->product)
            ->toList());
    }

    public function ordersOf(int $customer, int $page): array
    {
        return $this->db->from(Order::class)
            ->where(static fn (Order $o) => $o->customer->id === $customer)
            ->orderByDescending(static fn (Order $o) => $o->placedAt)
            ->orderByDescending(static fn (Order $o) => $o->id)
            ->skip(($page - 1) * self::PER_PAGE)
            ->take(self::PER_PAGE)
            ->select(static fn (Order $o) => new OrderListItem($o->id, $o->status, $o->placedAt, $o->total, \count($o->lines)))
            ->toList();
    }

    public function sales(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->db->from(Order::class)
            ->where(static fn (Order $o) => $o->placedAt >= $from && $o->placedAt < $to)
            ->groupBy(
                static fn (Order $o) => $o->status,
                static fn (OrderStatus $status, array $orders) => new SalesByStatus($status, \count($orders), array_sum(array_column($orders, 'total'))),
            )
            ->toList();
    }

    public function bestSellers(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->db->from(OrderLine::class)
            ->where(static fn (OrderLine $l) => $l->order->placedAt >= $from && $l->order->placedAt < $to)
            ->groupBy(
                static fn (OrderLine $l) => $l->product->name,
                static fn (string $product, array $lines) => new BestSeller($product, array_sum(array_column($lines, 'quantity'))),
            )
            ->orderByDescending(static fn (BestSeller $s) => $s->quantity)
            ->take(10)
            ->toList();
    }

    public function salesByMonth(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->db->from(Order::class)
            ->where(static fn (Order $o) => $o->placedAt >= $from && $o->placedAt < $to)
            ->groupBy(
                static fn (Order $o) => $o->placedAt->format('Y-m'),
                static fn (string $month, array $orders) => new SalesByMonth($month, \count($orders), array_sum(array_column($orders, 'total'))),
            )
            ->toList();
    }

    public function placeOrder(int $customer, array $quantities): ?int
    {
        try {
            return $this->db->transaction(static function (Database $db) use ($customer, $quantities): ?int {
                $ids = array_keys($quantities);
                $buyer = $db->from(Customer::class)->where(static fn (Customer $c) => $c->id === $customer)->first();
                $products = $db->from(Product::class)->where(static fn (Product $p) => \in_array($p->id, $ids, true))->orderBy(static fn (Product $p) => $p->id)->toList();
                if (null === $buyer || \count($products) !== \count($ids) || array_any($products, static fn (Product $p) => $p->stock < $quantities[$p->id])) {
                    return null;
                }
                $stock = $db->track(...$products);
                $order = new Order($buyer, OrderStatus::Pending, array_sum(array_map(static fn (Product $p) => $p->price * $quantities[$p->id], $products)), new \DateTimeImmutable());
                $lines = [];
                foreach ($products as $product) {
                    $product->stock -= $quantities[$product->id];
                    $lines[] = new OrderLine($order, $product, $quantities[$product->id], $product->price);
                }
                $db->insert($order, ...$lines);
                $stock->save();

                return $order->id;
            });
        } catch (StaleEntityException $e) {
            throw new Conflict(previous: $e);
        }
    }

    public function changePrice(int $product, int $price): bool
    {
        $entity = $this->db->from(Product::class)->where(static fn (Product $p) => $p->id === $product)->first();
        if (null === $entity) {
            return false;
        }
        $changes = $this->db->track($entity);
        $entity->price = $price;
        try {
            $changes->save();
        } catch (StaleEntityException $e) {
            throw new Conflict(previous: $e);
        }

        return true;
    }

    public function importReviews(int $product, array $reviews): int
    {
        $entity = $this->db->from(Product::class)->where(static fn (Product $p) => $p->id === $product)->first();
        if (null === $entity) {
            return 0;
        }
        $ids = array_column($reviews, 'customer');
        $customers = array_column($this->db->from(Customer::class)->where(static fn (Customer $c) => \in_array($c->id, $ids, true))->toList(), null, 'id');
        $now = new \DateTimeImmutable();
        $this->db->insert(...array_map(static fn (array $r) => new Review($entity, $customers[$r['customer']], $r['rating'], $r['comment'], $now), $reviews));

        return \count($reviews);
    }

    private static function detail(Order $order): OrderDetail
    {
        return new OrderDetail(
            $order->id,
            $order->status,
            $order->placedAt,
            $order->customer->name,
            $order->total,
            array_map(static fn (OrderLine $l) => new OrderLineItem($l->product->name, $l->quantity, $l->unitPrice), $order->lines),
        );
    }
}
