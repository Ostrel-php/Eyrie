<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

namespace Eyrie\Tests\Document\Bridge;

use Eyrie\Bridge\Symfony\Attribute\MapEntity;
use Eyrie\Tests\Document\Fixtures\Web\Editor;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Http\Attribute\CurrentUser;

final class EditorController
{
    public function show(Editor $editor): Response
    {
        return new Response($editor->email);
    }

    public function team(#[MapEntity(mapping: ['email' => 'email', 'city' => 'address.city'], include: ['team'])] Editor $editor): Response
    {
        return new Response($editor->team->name);
    }

    public function profile(#[CurrentUser] Editor $user): Response
    {
        return new Response($user->email.' of '.$user->team->name);
    }
}
