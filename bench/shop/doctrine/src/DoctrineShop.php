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
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use Doctrine\ORM\QueryBuilder;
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

final readonly class DoctrineShop implements Shop
{
    public function __construct(private EntityManagerInterface $em)
    {
    }

    public function categories(): array
    {
        return $this->em->createQueryBuilder()
            ->select('NEW '.CategoryItem::class.'(c.id, c.name, p.name, SIZE(c.products))')
            ->from(Category::class, 'c')
            ->leftJoin('c.parent', 'p')
            ->orderBy('c.name')
            ->getQuery()
            ->getResult();
    }

    public function products(?int $category, ?string $search, ?int $maxPrice, int $page): ProductList
    {
        $products = $this->em->createQueryBuilder()->from(Product::class, 'p');
        $expr = $products->expr();
        $products->where($expr->eq('p.active', 'true'));
        if (null !== $category) {
            $products->andWhere($expr->isMemberOf(':category', 'p.categories'))->setParameter('category', $category);
        }
        if (null !== $search) {
            $products->andWhere($expr->like((string) $expr->lower('p.name'), ':search'))->setParameter('search', '%'.addcslashes($search, '%_\\').'%');
        }
        if (null !== $maxPrice) {
            $products->andWhere($expr->lte('p.price', ':maxPrice'))->setParameter('maxPrice', $maxPrice);
        }

        return new ProductList((int) (clone $products)->select($expr->count('p.id'))->getQuery()->getSingleScalarResult(), $products
            ->select('NEW '.ProductListItem::class.'(p.id, p.name, p.price, p.stock, SIZE(p.reviews))')
            ->orderBy('p.price')
            ->addOrderBy('p.id')
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getResult());
    }

    public function product(int $id): ?ProductDetail
    {
        $query = $this->em->createQueryBuilder();
        $product = $query->select('p', 'c')
            ->from(Product::class, 'p')
            ->leftJoin('p.categories', 'c')
            ->where($query->expr()->eq('p.id', ':id'))
            ->orderBy('c.id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();
        if (null === $product) {
            return null;
        }
        $reviews = $this->em->createQueryBuilder()->from(Review::class, 'r');
        $reviews->where($reviews->expr()->eq('r.product', ':id'))->setParameter('id', $id);
        $rating = (clone $reviews)->select($reviews->expr()->avg('r.rating'))->getQuery()->getSingleScalarResult();

        return new ProductDetail(
            $product->id,
            $product->name,
            $product->description,
            $product->price,
            $product->stock,
            $product->categories->map(static fn (Category $c) => $c->name)->getValues(),
            null === $rating ? null : (float) $rating,
            $reviews
                ->select('NEW '.ReviewItem::class.'(c.name, r.rating, r.comment, r.createdAt)')
                ->join('r.customer', 'c')
                ->orderBy('r.createdAt', 'DESC')
                ->addOrderBy('r.id', 'DESC')
                ->setMaxResults(5)
                ->getQuery()
                ->getResult(),
        );
    }

    public function order(int $id): ?OrderDetail
    {
        $query = $this->orders();
        $order = $query->where($query->expr()->eq('o.id', ':id'))
            ->orderBy('l.id')
            ->setParameter('id', $id)
            ->getQuery()
            ->getOneOrNullResult();

        return null === $order ? null : self::detail($order);
    }

    public function export(int $after): array
    {
        $query = $this->orders();

        return array_map(self::detail(...), $query
            ->where($query->expr()->gt('o.id', ':after'))
            ->andWhere($query->expr()->lte('o.id', ':last'))
            ->orderBy('o.id')
            ->addOrderBy('l.id')
            ->setParameter('after', $after)
            ->setParameter('last', $after + self::PER_EXPORT)
            ->getQuery()
            ->getResult());
    }

    public function ordersOf(int $customer, int $page): array
    {
        $query = $this->em->createQueryBuilder();

        return $query->select('NEW '.OrderListItem::class.'(o.id, o.status, o.placedAt, o.total, SIZE(o.lines))')
            ->from(Order::class, 'o')
            ->where($query->expr()->eq('o.customer', ':customer'))
            ->orderBy('o.placedAt', 'DESC')
            ->addOrderBy('o.id', 'DESC')
            ->setParameter('customer', $customer)
            ->setFirstResult(($page - 1) * self::PER_PAGE)
            ->setMaxResults(self::PER_PAGE)
            ->getQuery()
            ->getResult();
    }

    public function sales(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $query = $this->em->createQueryBuilder();
        $expr = $query->expr();
        $rows = $query->select('o.status', $expr->count('o.id').' AS orders', 'SUM(o.total) AS total')
            ->from(Order::class, 'o')
            ->where($expr->gte('o.placedAt', ':from'))
            ->andWhere($expr->lt('o.placedAt', ':to'))
            ->groupBy('o.status')
            ->orderBy('o.status')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row) => new SalesByStatus($row['status'], (int) $row['orders'], (int) $row['total']), $rows);
    }

    public function bestSellers(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $query = $this->em->createQueryBuilder();
        $rows = $query->select('p.name', 'SUM(l.quantity) AS quantity')
            ->from(OrderLine::class, 'l')
            ->join('l.order', 'o')
            ->join('l.product', 'p')
            ->where($query->expr()->gte('o.placedAt', ':from'))
            ->andWhere($query->expr()->lt('o.placedAt', ':to'))
            ->groupBy('p.name')
            ->orderBy('quantity', 'DESC')
            ->addOrderBy('p.name')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->setMaxResults(10)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row) => new BestSeller($row['name'], (int) $row['quantity']), $rows);
    }

    public function salesByMonth(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $query = $this->em->createQueryBuilder();
        // DQL cannot format a date: TO_CHAR is a function of this application
        $rows = $query->select("TO_CHAR(o.placedAt, 'YYYY-MM') AS month", $query->expr()->count('o.id').' AS orders', 'SUM(o.total) AS total')
            ->from(Order::class, 'o')
            ->where($query->expr()->gte('o.placedAt', ':from'))
            ->andWhere($query->expr()->lt('o.placedAt', ':to'))
            ->groupBy('month')
            ->orderBy('month')
            ->setParameter('from', $from)
            ->setParameter('to', $to)
            ->getQuery()
            ->getResult();

        return array_map(static fn (array $row) => new SalesByMonth($row['month'], (int) $row['orders'], (int) $row['total']), $rows);
    }

    public function placeOrder(int $customer, array $quantities): ?int
    {
        try {
            return $this->em->wrapInTransaction(static function (EntityManagerInterface $em) use ($customer, $quantities): ?int {
                $buyer = $em->find(Customer::class, $customer);
                $products = $em->getRepository(Product::class)->findBy(['id' => array_keys($quantities)], ['id' => 'ASC']);
                if (null === $buyer || \count($products) !== \count($quantities) || array_any($products, static fn (Product $p) => $p->stock < $quantities[$p->id])) {
                    return null;
                }
                $order = new Order($buyer, OrderStatus::Pending, array_sum(array_map(static fn (Product $p) => $p->price * $quantities[$p->id], $products)), new \DateTimeImmutable());
                foreach ($products as $product) {
                    $product->stock -= $quantities[$product->id];
                    $order->lines->add(new OrderLine($order, $product, $quantities[$product->id], $product->price));
                }
                $em->persist($order);
                $em->flush();

                return $order->id;
            });
        } catch (OptimisticLockException $e) {
            throw new Conflict(previous: $e);
        }
    }

    public function changePrice(int $product, int $price): bool
    {
        $entity = $this->em->find(Product::class, $product);
        if (null === $entity) {
            return false;
        }
        $entity->price = $price;
        try {
            $this->em->flush();
        } catch (OptimisticLockException $e) {
            throw new Conflict(previous: $e);
        }

        return true;
    }

    public function importReviews(int $product, array $reviews): int
    {
        $entity = $this->em->find(Product::class, $product);
        if (null === $entity) {
            return 0;
        }
        $now = new \DateTimeImmutable();
        foreach ($reviews as $review) {
            $this->em->persist(new Review($entity, $this->em->getReference(Customer::class, $review['customer']), $review['rating'], $review['comment'], $now));
        }
        $this->em->flush();

        return \count($reviews);
    }

    /** The orders with their customer, lines and products. */
    private function orders(): QueryBuilder
    {
        return $this->em->createQueryBuilder()
            ->select('o', 'c', 'l', 'p')
            ->from(Order::class, 'o')
            ->join('o.customer', 'c')
            ->leftJoin('o.lines', 'l')
            ->leftJoin('l.product', 'p');
    }

    private static function detail(Order $order): OrderDetail
    {
        return new OrderDetail(
            $order->id,
            $order->status,
            $order->placedAt,
            $order->customer->name,
            $order->total,
            $order->lines->map(static fn (OrderLine $l) => new OrderLineItem($l->product->name, $l->quantity, $l->unitPrice))->getValues(),
        );
    }
}
