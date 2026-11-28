<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\EventListener;

use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Event\TransportWebhookEvent;
use Mautic\EmailBundle\Model\TransportCallback;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Processes Amazon SES feedback (bounces and complaints) that Amazon SNS posts to /mailer/callback.
 *
 * Every SNS message is authenticated with its signature before anything is done with it, and
 * Mautic only ever contacts sns.<region>.amazonaws.com hosts (to fetch the signing certificate
 * and to confirm a subscription).
 */
final class AmazonSnsCallbackSubscriber implements EventSubscriberInterface
{
    public const TYPE_NOTIFICATION         = 'Notification';
    public const TYPE_SUBSCRIPTION_CONFIRM = 'SubscriptionConfirmation';
    public const TYPE_UNSUBSCRIBE_CONFIRM  = 'UnsubscribeConfirmation';

    private const SNS_HOST_PATTERN = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/';

    private const SIGNED_KEYS = [
        self::TYPE_NOTIFICATION         => ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'],
        self::TYPE_SUBSCRIPTION_CONFIRM => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
        self::TYPE_UNSUBSCRIBE_CONFIRM  => ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'],
    ];

    /**
     * @var array<string, string>
     */
    private array $certificates = [];

    public function __construct(
        private TransportCallback $transportCallback,
        private HttpClientInterface $httpClient,
        private LoggerInterface $logger,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            EmailEvents::ON_TRANSPORT_WEBHOOK => 'processCallback',
        ];
    }

    public function processCallback(TransportWebhookEvent $event): void
    {
        $message = $this->parseSnsMessage($event->getRequest()->getContent());

        if (null === $message) {
            // Not an SNS message; leave it to other transports.
            return;
        }

        $event->stopPropagation();

        if (!$this->isSignatureValid($message)) {
            $this->logger->warning('Amazon SNS callback: rejected a message with an invalid signature.', [
                'type'      => $message['Type'],
                'topic_arn' => $message['TopicArn'] ?? null,
            ]);
            $event->setResponse(new Response('Invalid SNS message signature', Response::HTTP_FORBIDDEN));

            return;
        }

        switch ($message['Type']) {
            case self::TYPE_SUBSCRIPTION_CONFIRM:
                if (!$this->confirmSubscription($message)) {
                    $event->setResponse(new Response('Could not confirm the SNS subscription', Response::HTTP_BAD_REQUEST));

                    return;
                }
                break;
            case self::TYPE_NOTIFICATION:
                $this->processNotification((string) $message['Message']);
                break;
        }

        $event->setResponse(new Response('OK', Response::HTTP_OK));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseSnsMessage(string $content): ?array
    {
        if ('' === $content) {
            return null;
        }

        try {
            $message = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (
            !is_array($message)
            || !isset($message['Type'], $message['TopicArn'], $message['Signature'], $message['SigningCertURL'])
            || !is_string($message['Type'])
            || !array_key_exists($message['Type'], self::SIGNED_KEYS)
        ) {
            return null;
        }

        return $message;
    }

    /**
     * @param array<string, mixed> $message
     */
    private function isSignatureValid(array $message): bool
    {
        $algorithm = match ((string) ($message['SignatureVersion'] ?? '')) {
            '1'     => OPENSSL_ALGO_SHA1,
            '2'     => OPENSSL_ALGO_SHA256,
            default => null,
        };

        if (null === $algorithm || !$this->isSnsUrl((string) $message['SigningCertURL'], true)) {
            return false;
        }

        $signature = base64_decode((string) $message['Signature'], true);
        if (false === $signature) {
            return false;
        }

        $certificate = $this->getCertificate((string) $message['SigningCertURL']);
        if (null === $certificate) {
            return false;
        }

        $publicKey = openssl_pkey_get_public($certificate);
        if (false === $publicKey) {
            return false;
        }

        return 1 === openssl_verify($this->buildStringToSign($message), $signature, $publicKey, $algorithm);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function buildStringToSign(array $message): string
    {
        $stringToSign = '';
        foreach (self::SIGNED_KEYS[$message['Type']] as $key) {
            if (isset($message[$key])) {
                $stringToSign .= $key."\n".$message[$key]."\n";
            }
        }

        return $stringToSign;
    }

    private function getCertificate(string $url): ?string
    {
        if (!isset($this->certificates[$url])) {
            try {
                $response = $this->httpClient->request('GET', $url, ['max_redirects' => 0]);
                if (Response::HTTP_OK !== $response->getStatusCode()) {
                    return null;
                }
                $this->certificates[$url] = $response->getContent();
            } catch (\Throwable $e) {
                $this->logger->error('Amazon SNS callback: could not fetch the signing certificate.', ['url' => $url, 'error' => $e->getMessage()]);

                return null;
            }
        }

        return $this->certificates[$url];
    }

    /**
     * @param array<string, mixed> $message
     */
    private function confirmSubscription(array $message): bool
    {
        $url = (string) ($message['SubscribeURL'] ?? '');
        if (!$this->isSnsUrl($url, false)) {
            $this->logger->warning('Amazon SNS callback: refused to confirm a subscription on a non-SNS host.', ['url' => $url]);

            return false;
        }

        try {
            $response = $this->httpClient->request('GET', $url, ['max_redirects' => 0]);
            if (Response::HTTP_OK !== $response->getStatusCode()) {
                $this->logger->error('Amazon SNS callback: subscription confirmation failed.', ['topic_arn' => $message['TopicArn'], 'status' => $response->getStatusCode()]);

                return false;
            }
        } catch (\Throwable $e) {
            $this->logger->error('Amazon SNS callback: subscription confirmation failed.', ['topic_arn' => $message['TopicArn'], 'error' => $e->getMessage()]);

            return false;
        }

        $this->logger->info('Amazon SNS callback: confirmed the subscription.', ['topic_arn' => $message['TopicArn']]);

        return true;
    }

    private function isSnsUrl(string $url, bool $isCertificate): bool
    {
        $parts = parse_url($url);

        if (!is_array($parts) || 'https' !== ($parts['scheme'] ?? null) || isset($parts['user']) || isset($parts['port'])) {
            return false;
        }

        if (!preg_match(self::SNS_HOST_PATTERN, strtolower($parts['host'] ?? ''))) {
            return false;
        }

        return !$isCertificate || str_ends_with($parts['path'] ?? '', '.pem');
    }

    private function processNotification(string $body): void
    {
        try {
            $notification = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            $this->logger->warning('Amazon SNS callback: the notification body is not JSON; ignoring it.');

            return;
        }

        if (!is_array($notification)) {
            return;
        }

        // SES identity notifications use "notificationType", configuration set event publishing uses "eventType".
        $type = $notification['notificationType'] ?? $notification['eventType'] ?? null;

        match ($type) {
            'Bounce'    => $this->processBounce($notification['bounce'] ?? []),
            'Complaint' => $this->processComplaint($notification['complaint'] ?? []),
            default     => null,
        };
    }

    /**
     * @param array<string, mixed> $bounce
     */
    private function processBounce(array $bounce): void
    {
        if ('Permanent' !== ($bounce['bounceType'] ?? null)) {
            // Transient and undetermined bounces may succeed later; SES keeps retrying those.
            return;
        }

        foreach ($bounce['bouncedRecipients'] ?? [] as $recipient) {
            $address = $this->normalizeAddress($recipient['emailAddress'] ?? null);
            if (null === $address) {
                continue;
            }

            $reason = $recipient['diagnosticCode'] ?? sprintf('Permanent bounce (%s)', $bounce['bounceSubType'] ?? 'General');
            $this->transportCallback->addFailureByAddress($address, (string) $reason, DNC::BOUNCED);
        }
    }

    /**
     * @param array<string, mixed> $complaint
     */
    private function processComplaint(array $complaint): void
    {
        $feedbackType = $complaint['complaintFeedbackType'] ?? null;
        $reason       = $feedbackType ? sprintf('Complaint reported via Amazon SES (%s)', $feedbackType) : 'Complaint reported via Amazon SES';

        foreach ($complaint['complainedRecipients'] ?? [] as $recipient) {
            $address = $this->normalizeAddress($recipient['emailAddress'] ?? null);
            if (null === $address) {
                continue;
            }

            $this->transportCallback->addFailureByAddress($address, $reason, DNC::UNSUBSCRIBED);
        }
    }

    private function normalizeAddress(mixed $address): ?string
    {
        if (!is_string($address)) {
            return null;
        }

        if (preg_match('/<([^>]+)>/', $address, $matches)) {
            $address = $matches[1];
        }

        $address = trim($address);

        return '' === $address ? null : $address;
    }
}
