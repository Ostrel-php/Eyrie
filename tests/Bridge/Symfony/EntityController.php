<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Bridge\Symfony;

use Eyrie\Bridge\Symfony\Attribute\MapEntity;
use Eyrie\Tests\Fixtures\Accounts\Account;
use Eyrie\Tests\Fixtures\Accounts\Badge;
use Eyrie\Tests\Fixtures\Accounts\Member;
use Eyrie\Tests\Fixtures\Accounts\Seat;
use Eyrie\Tests\Fixtures\Accounts\Shop;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\MapQueryParameter;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class EntityController
{
    public function show(Account $account): Response
    {
        return new Response($account->email);
    }

    public function given(#[MapEntity(id: 'number', message: 'No such account.')] Account $account): Response
    {
        return new Response($account->email);
    }

    public function mapped(#[MapEntity(mapping: ['address' => 'email'])] Account $account): Response
    {
        return new Response((string) $account->id);
    }

    public function optional(?Account $account): Response
    {
        return new Response($account->email ?? 'nobody');
    }

    public function member(Member $member): Response
    {
        return new Response($member->email);
    }

    public function wrong(#[MapEntity(mapping: ['id' => 'number'])] Account $account): Response
    {
        return new Response($account->email);
    }

    public function seat(#[MapEntity(mapping: ['account' => 'account', 'number' => 'number'])] Seat $seat): Response
    {
        return new Response($seat->room);
    }

    public function composite(Seat $seat): Response
    {
        return new Response($seat->room);
    }

    public function badge(#[MapEntity(mapping: ['token' => 'token'])] Badge $badge): Response
    {
        return new Response($badge->label);
    }

    public function owner(#[MapEntity(mapping: ['token' => 'token'], include: ['owner'])] Badge $badge): Response
    {
        return new Response($badge->owner->email);
    }

    public function source(#[MapQueryParameter] ?Account $account = null): Response
    {
        return new Response($account->email ?? 'no filter');
    }

    public function disabled(#[MapEntity(disabled: true)] ?Account $account = null): Response
    {
        return new Response($account->email ?? 'left to the others');
    }

    public function shop(Shop $shop): Response
    {
        return new Response($shop->name);
    }

    public function profile(#[CurrentUser] Account $user): Response
    {
        return new Response($user->email);
    }
}
