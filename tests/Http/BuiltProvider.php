<?php

/**
 * This file is part of Milpa Framework — the composer create-project starting point for a Milpa app.
 *
 * (c) Rodrigo Vicente - TeamX Agency — https://teamx.agency <hola@teamx.agency>
 *
 * @license Apache-2.0
 *
 * @link    https://github.com/getmilpa/framework
 */

declare(strict_types=1);

namespace App\Tests\Http;

use Milpa\Command\CommandProvider;
use Milpa\Command\Effect\EffectProfile;
use Milpa\Command\Operation;

/** A provider of `config/operations.php` that remembers it was built. */
final class BuiltProvider implements CommandProvider
{
    public static bool $built = false;

    public function __construct()
    {
        self::$built = true;
    }

    /** @return list<Operation> */
    public function operations(): array
    {
        return [new Operation('shelf.read', 'Read the shelf.', static fn (): array => [], surfaces: ['cli', 'http'], effects: EffectProfile::readOnly())];
    }
}
