<?php

/**
 * Tests for include/Requirements.php.
 */

namespace StaticMaps\Tests\Unit;

use PHPUnit\Framework\TestCase;
use StaticMaps\Requirements;

/**
 * The extension check at startup.
 */
final class RequirementsTest extends TestCase
{
    /**
     * The PHP running the tests has everything (the tests need it too), so nothing is missing.
     *
     * @return void
     */
    public function testNothingMissing(): void
    {
        $this->assertSame([], Requirements::missing());
    }
}
