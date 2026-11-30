<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Tests\Unit\Log;

use Mautic\MessengerBundle\Log\FailureLogFormatter;
use Monolog\Level;
use Monolog\LogRecord;
use PHPUnit\Framework\TestCase;

final class FailureLogFormatterTest extends TestCase
{
    public function testItKeepsTheMessageClassAndDropsTheErrorText(): void
    {
        $record = new LogRecord(
            new \DateTimeImmutable('2026-11-30T12:00:00+00:00'),
            'messenger',
            Level::Critical,
            'Error thrown while handling message {class}. Removing from transport after {retryCount} retries. Error: "{error}"',
            [
                'class'      => 'Symfony\Component\Mailer\Messenger\SendEmailMessage',
                'message_id' => 42,
                'retryCount' => 3,
                'error'      => 'Email address is not verified: someone@example.com',
                'exception'  => new \RuntimeException('Email address is not verified: someone@example.com'),
            ]
        );

        $line = (new FailureLogFormatter())->format($record);
        $data = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('someone@example.com', $line);
        $this->assertSame('CRITICAL', $data['level']);
        $this->assertSame('Error thrown while handling message Symfony\Component\Mailer\Messenger\SendEmailMessage. Removing from transport after 3 retries.', $data['message']);
        $this->assertSame('Symfony\Component\Mailer\Messenger\SendEmailMessage', $data['message_class']);
        $this->assertSame('42', $data['message_id']);
        $this->assertSame(3, $data['retry_count']);
        $this->assertSame(\RuntimeException::class, $data['error_class']);
        $this->assertTrue($data['removed']);
    }

    public function testARetryIsNotMarkedRemoved(): void
    {
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'messenger',
            Level::Warning,
            'Error thrown while handling message {class}. Sending for retry #{retryCount} using {delay} ms delay. Error: "{error}"',
            ['class' => 'X', 'retryCount' => 1, 'delay' => 1000, 'error' => 'boom', 'exception' => new \LogicException('boom')]
        );

        $data = json_decode((new FailureLogFormatter())->format($record), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('Error thrown while handling message X. Sending for retry #1 using 1000 ms delay.', $data['message']);
        $this->assertArrayNotHasKey('removed', $data);
    }

    public function testItDropsErrorTextAlreadyFilledIntoTheMessage(): void
    {
        $record = new LogRecord(
            new \DateTimeImmutable(),
            'messenger',
            Level::Critical,
            'Error thrown while handling message X. Removing from transport after 3 retries. Error: "Rejected: "someone@example.com" is blocked."',
            ['class' => 'X', 'retryCount' => 3, 'exception' => new \RuntimeException('Rejected: "someone@example.com" is blocked.')]
        );

        $line = (new FailureLogFormatter())->format($record);
        $data = json_decode($line, true, 512, JSON_THROW_ON_ERROR);

        $this->assertStringNotContainsString('someone@example.com', $line);
        $this->assertSame('Error thrown while handling message X. Removing from transport after 3 retries.', $data['message']);
        $this->assertTrue($data['removed']);
    }
}
