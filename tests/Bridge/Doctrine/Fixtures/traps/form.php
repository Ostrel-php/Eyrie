<?php

/*
 * This Source Code Form is subject to the terms of the Mozilla Public
 * License, v. 2.0. If a copy of the MPL was not distributed with this
 * file, You can obtain one at https://mozilla.org/MPL/2.0/.
 */

declare(strict_types=1);

// What the port reads of symfony/form, which is not installed

namespace Symfony\Component\Form;

interface FormInterface
{
    public function handleRequest(mixed $request = null): static;
}
