<?php

declare(strict_types=1);

namespace Mautic\Middleware\Tests;

use Mautic\Middleware\TrustMiddleware;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpKernel\HttpKernelInterface;

final class ConfigAwareTraitTest extends TestCase
{
    private string|false $previous;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previous = getenv('MAUTIC_CONFIG_PARAMETERS');
    }

    protected function tearDown(): void
    {
        false === $this->previous
            ? putenv('MAUTIC_CONFIG_PARAMETERS')
            : putenv('MAUTIC_CONFIG_PARAMETERS='.$this->previous);
        parent::tearDown();
    }

    public function testEnvironmentParametersOverrideLocalConfiguration(): void
    {
        putenv('MAUTIC_CONFIG_PARAMETERS='.json_encode([
            'trusted_hosts'   => ['^m\.example\.test$'],
            'trusted_proxies' => ['10.0.0.0/8'],
        ]));

        $config = $this->createConfigAware()->getConfig();

        $this->assertSame(['^m\.example\.test$'], $config['trusted_hosts']);
        $this->assertSame(['10.0.0.0/8'], $config['trusted_proxies']);
    }

    public function testInvalidEnvironmentJsonIsIgnored(): void
    {
        putenv('MAUTIC_CONFIG_PARAMETERS={not json');

        $this->assertIsArray($this->createConfigAware()->getConfig());
    }

    private function createConfigAware(): TrustMiddleware
    {
        return new TrustMiddleware($this->createMock(HttpKernelInterface::class));
    }
}
