<?php

namespace App\Tests\Functional;

use Sentry\Options;
use Sentry\State\HubInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Error reporting (GlitchTip via the Sentry SDK) is switched by SENTRY_DSN alone.
 */
class ErrorReportingTest extends KernelTestCase
{
    private const DSN = 'https://publickey@errors.example.com/7';

    protected function tearDown(): void
    {
        unset($_SERVER['SENTRY_DSN'], $_ENV['SENTRY_DSN']);
        parent::tearDown();
    }

    public function testStaysInertWithoutDsn(): void
    {
        unset($_SERVER['SENTRY_DSN'], $_ENV['SENTRY_DSN']);

        self::assertNull($this->bootedDsn(), 'no SENTRY_DSN: nothing may be sent');
    }

    public function testStaysInertWithEmptyDsn(): void
    {
        $_SERVER['SENTRY_DSN'] = $_ENV['SENTRY_DSN'] = '';

        self::assertNull($this->bootedDsn(), 'empty SENTRY_DSN (as in .env.example): nothing may be sent');
    }

    public function testReportsToTheConfiguredDsn(): void
    {
        $_SERVER['SENTRY_DSN'] = $_ENV['SENTRY_DSN'] = self::DSN;

        // Read the client options only: building the client with a DSN would
        // register Sentry's global error handlers for the rest of the test run.
        self::bootKernel();
        $options = static::getContainer()->get('sentry.client.options');

        self::assertInstanceOf(Options::class, $options);
        self::assertSame(self::DSN, (string) $options->getDsn());
    }

    public function testEventsCarryTheKernelEnvironment(): void
    {
        self::bootKernel();
        $client = static::getContainer()->get(HubInterface::class)->getClient();

        self::assertNotNull($client);
        self::assertSame('test', $client->getOptions()->getEnvironment());
    }

    public function testRequestBodiesAndPiiAreNeverSent(): void
    {
        self::bootKernel();
        $options = static::getContainer()->get(HubInterface::class)->getClient()?->getOptions();

        self::assertNotNull($options);
        self::assertSame('none', $options->getMaxRequestBodySize(), 'form bodies (inquiries, admin password) must stay out of GlitchTip');
        self::assertFalse($options->shouldSendDefaultPii());
    }

    private function bootedDsn(): ?string
    {
        self::bootKernel();
        $client = static::getContainer()->get(HubInterface::class)->getClient();
        self::assertNotNull($client);

        $dsn = $client->getOptions()->getDsn();

        return null === $dsn ? null : (string) $dsn;
    }
}
