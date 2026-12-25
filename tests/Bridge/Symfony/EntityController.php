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
use Eyrie\Tests\Fixtures\Accounts\Member;
use Symfony\Component\HttpFoundation\Response;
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

    public function profile(#[CurrentUser] Account $user): Response
    {
        return new Response($user->email);
    }
}
