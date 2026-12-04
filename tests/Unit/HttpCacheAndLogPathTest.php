<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Http;
use PHPUnit\Framework\TestCase;

/**
 * The header list every PHP response carries (checked as a list because the
 * CLI SAPI sends no headers).
 */
final class HttpCacheAndLogPathTest extends TestCase
{
    public function testEveryResponseTellsLiteSpeedNotToCacheItAndVariesOnTheCookie(): void
    {
        foreach ([true, false] as $production) {
            $headers = Http::securityHeaders($production);

            self::assertContains('X-LiteSpeed-Cache-Control: no-cache', $headers);
            self::assertContains('Vary: Cookie', $headers);
        }
    }

    public function testHstsIsSentInProductionOnly(): void
    {
        $hsts = 'Strict-Transport-Security: max-age=31536000; includeSubDomains; preload';

        self::assertContains($hsts, Http::securityHeaders(true));
        self::assertNotContains($hsts, Http::securityHeaders(false));
    }
}
