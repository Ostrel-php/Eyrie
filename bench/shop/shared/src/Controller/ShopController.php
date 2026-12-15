<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Shop\Controller;

use Shop\Conflict;
use Shop\Shop;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Routing\Attribute\Route;

final readonly class ShopController
{
    public function __construct(private Shop $shop)
    {
    }

    /** The cost of Symfony alone, to compare the other routes with. */
    #[Route('/ping', methods: 'GET')]
    public function ping(): JsonResponse
    {
        return new JsonResponse('pong');
    }

    /** The processor time used by the container since it was started, in microseconds: for run.php. */
    #[Route('/cpu', methods: 'GET')]
    public function cpu(): JsonResponse
    {
        return new JsonResponse((int) explode(' ', (string) file_get_contents('/sys/fs/cgroup/cpu.stat'))[1]);
    }

    #[Route('/categories', methods: 'GET')]
    public function categories(): JsonResponse
    {
        return new JsonResponse($this->shop->categories());
    }

    #[Route('/products', methods: 'GET')]
    public function products(
        #[MapQueryParameter] ?int $category = null,
        #[MapQueryParameter] ?string $search = null,
        #[MapQueryParameter] ?int $maxPrice = null,
        #[MapQueryParameter] int $page = 1,
    ): JsonResponse {
        return new JsonResponse($this->shop->products($category, null === $search ? null : mb_strtolower($search), $maxPrice, max(1, $page)));
    }

    #[Route('/products/{id<\d+>}', methods: 'GET')]
    public function product(int $id): JsonResponse
    {
        return self::found($this->shop->product($id));
    }

    #[Route('/products/{id<\d+>}', methods: 'PATCH')]
    public function changePrice(int $id, #[MapQueryParameter] int $price): JsonResponse
    {
        try {
            return $this->shop->changePrice($id, $price) ? new JsonResponse(['price' => $price]) : self::found(null);
        } catch (Conflict) {
            return new JsonResponse(['error' => 'conflict'], 409);
        }
    }

    #[Route('/products/{id<\d+>}/reviews', methods: 'POST')]
    public function importReviews(int $id, Request $request): JsonResponse
    {
        /** @var list<array{customer: int, rating: int, comment: string}> $reviews */
        $reviews = $request->toArray();

        return new JsonResponse(['created' => $this->shop->importReviews($id, $reviews)], 201);
    }

    #[Route('/orders/{id<\d+>}', methods: 'GET')]
    public function order(int $id): JsonResponse
    {
        return self::found($this->shop->order($id));
    }

    #[Route('/orders', methods: 'GET')]
    public function export(#[MapQueryParameter] int $after = 0): JsonResponse
    {
        return new JsonResponse($this->shop->export($after));
    }

    #[Route('/customers/{id<\d+>}/orders', methods: 'GET')]
    public function orders(int $id, #[MapQueryParameter] int $page = 1): JsonResponse
    {
        return new JsonResponse($this->shop->ordersOf($id, max(1, $page)));
    }

    /** The body holds the quantities by product: `{"12": 1, "345": 2}`. */
    #[Route('/customers/{id<\d+>}/orders', methods: 'POST')]
    public function placeOrder(int $id, Request $request): JsonResponse
    {
        /** @var non-empty-array<int, int> $quantities */
        $quantities = $request->toArray();
        try {
            $order = $this->shop->placeOrder($id, $quantities);
        } catch (Conflict) {
            return new JsonResponse(['error' => 'conflict'], 409);
        }

        return null === $order ? new JsonResponse(['error' => 'unavailable'], 422) : new JsonResponse(['id' => $order], 201);
    }

    #[Route('/sales', methods: 'GET')]
    public function sales(#[MapQueryParameter] string $from, #[MapQueryParameter] string $to): JsonResponse
    {
        $utc = new \DateTimeZone('UTC');

        return new JsonResponse($this->shop->sales(new \DateTimeImmutable($from, $utc), new \DateTimeImmutable($to, $utc)));
    }

    #[Route('/best-sellers', methods: 'GET')]
    public function bestSellers(#[MapQueryParameter] string $from, #[MapQueryParameter] string $to): JsonResponse
    {
        return new JsonResponse($this->shop->bestSellers(new \DateTimeImmutable($from), new \DateTimeImmutable($to)));
    }

    #[Route('/sales-by-month', methods: 'GET')]
    public function salesByMonth(#[MapQueryParameter] string $from, #[MapQueryParameter] string $to): JsonResponse
    {
        return new JsonResponse($this->shop->salesByMonth(new \DateTimeImmutable($from), new \DateTimeImmutable($to)));
    }

    private static function found(?object $view): JsonResponse
    {
        return null === $view ? new JsonResponse(['error' => 'not found'], 404) : new JsonResponse($view);
    }
}
