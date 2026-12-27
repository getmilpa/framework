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

use PHPUnit\Framework\Attributes\TestWith;

/**
 * `HEAD` answers what `GET` would, without the body, through the front controller a house is born with.
 *
 * A load balancer and a link checker ask with it: a page that exists and says 404 to them is a house taken for dead.
 */
final class AHeadIsAnsweredLikeItsGetTest extends IsolatedHttpTestCase
{
    #[TestWith(['/', '*/*', 200])]
    #[TestWith(['/nope', '*/*', 404])]
    #[TestWith(['/nope', 'application/json', 404])]
    public function testTheStatusIsTheSameAndTheBodyIsLeftOut(string $path, string $accept, int $status): void
    {
        [$gotStatus, $gotBody] = $this->ask('GET', $path, $accept);
        [$headStatus, $headBody] = $this->ask('HEAD', $path, $accept);

        self::assertSame($status, $gotStatus);
        self::assertNotSame('', $gotBody, 'there is a body to leave out');
        self::assertSame([$status, ''], [$headStatus, $headBody]);
    }

    /** @return array{int, string} */
    private function ask(string $method, string $path, string $accept): array
    {
        $script = <<<'PHP'
            [, $root, $_SERVER['REQUEST_METHOD'], $_SERVER['REQUEST_URI'], $_SERVER['HTTP_ACCEPT']] = $argv;
            $_SERVER['HTTP_HOST'] = 'localhost';
            ob_start();
            require $root . '/public/index.php';
            $body = ob_get_clean();
            echo json_encode([http_response_code(), $body], JSON_THROW_ON_ERROR);
            PHP;
        exec(implode(' ', array_map(escapeshellarg(...), [\PHP_BINARY, '-r', $script, '--', $this->root, $method, $path, $accept])) . ' 2>&1', $out, $code);
        self::assertSame(0, $code, implode("\n", $out));

        return json_decode(implode("\n", $out), true, 512, \JSON_THROW_ON_ERROR);
    }
}
