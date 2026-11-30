<?php

declare(strict_types=1);

namespace Mautic\MessengerBundle\Log;

use Monolog\Formatter\FormatterInterface;
use Monolog\LogRecord;

/**
 * One JSON line per Messenger warning or error (retries, and messages removed
 * from a queue), for log aggregation. It keeps the message class, the retry
 * count and the exception class, and drops the exception message: for email
 * it often names the recipient.
 */
final class FailureLogFormatter implements FormatterInterface
{
    public function format(LogRecord $record): string
    {
        $context   = $record->context;
        $exception = $context['exception'] ?? null;
        $error     = $exception instanceof \Throwable ? $exception::class : null;

        // The error text goes whether the message still has its {error}
        // placeholder or a processor has already filled it in.
        $message = preg_replace('/ Error: ".*"$/s', '', $record->message);
        $message = preg_replace_callback(
            '/\{(class|retryCount|delay|message_id)\}/',
            static fn (array $m): string => (string) ($context[$m[1]] ?? ''),
            (string) $message
        );

        return json_encode(array_filter([
            'time'          => $record->datetime->format(\DateTimeInterface::RFC3339_EXTENDED),
            'level'         => $record->level->getName(),
            'channel'       => $record->channel,
            'message'       => $message,
            'message_class' => $context['class'] ?? null,
            'message_id'    => isset($context['message_id']) ? (string) $context['message_id'] : null,
            'retry_count'   => $context['retryCount'] ?? null,
            'error_class'   => $error,
            'removed'       => str_contains($record->message, 'Removing from transport') ? true : null,
        ], static fn ($v): bool => null !== $v), JSON_UNESCAPED_SLASHES)."\n";
    }

    public function formatBatch(array $records): string
    {
        return implode('', array_map($this->format(...), $records));
    }
}
