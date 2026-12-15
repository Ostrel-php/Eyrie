<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Shop;

use Shop\Dto\BestSeller;
use Shop\Dto\CategoryItem;
use Shop\Dto\OrderDetail;
use Shop\Dto\OrderListItem;
use Shop\Dto\ProductDetail;
use Shop\Dto\ProductList;
use Shop\Dto\SalesByMonth;
use Shop\Dto\SalesByStatus;

/** What the shop does: each application implements it with its ORM, and everything else is shared. */
interface Shop
{
    public const int PER_PAGE = 20;
    public const int PER_EXPORT = 500;

    /** @return list<CategoryItem> */
    public function categories(): array;

    /** The active products by price, filtered: a page and the number of matching products. */
    public function products(?int $category, ?string $search, ?int $maxPrice, int $page): ProductList;

    /** A product with its categories, average rating and last reviews. */
    public function product(int $id): ?ProductDetail;

    /** An order with its customer, lines and products. */
    public function order(int $id): ?OrderDetail;

    /** @return list<OrderDetail> the 500 orders after an id, to export them: many entities in one request */
    public function export(int $after): array;

    /** @return list<OrderListItem> the last orders of a customer */
    public function ordersOf(int $customer, int $page): array;

    /** @return list<SalesByStatus> */
    public function sales(\DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /** @return list<BestSeller> the ten products sold the most in a period */
    public function bestSellers(\DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /** @return list<SalesByMonth> */
    public function salesByMonth(\DateTimeImmutable $from, \DateTimeImmutable $to): array;

    /**
     * Creates an order and takes its products from the stock.
     *
     * @param non-empty-array<int, int> $quantities by product
     *
     * @return int|null id of the order, null when the customer or a product does not exist, or is out of stock
     *
     * @throws Conflict
     */
    public function placeOrder(int $customer, array $quantities): ?int;

    /**
     * @return bool whether the product exists
     *
     * @throws Conflict
     */
    public function changePrice(int $product, int $price): bool;

    /**
     * @param list<array{customer: int, rating: int, comment: string}> $reviews
     *
     * @return int number of reviews created
     */
    public function importReviews(int $product, array $reviews): int;
}
