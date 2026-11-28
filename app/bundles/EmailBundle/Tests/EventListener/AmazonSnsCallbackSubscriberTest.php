<?php

declare(strict_types=1);

namespace Mautic\EmailBundle\Tests\EventListener;

use Mautic\EmailBundle\EmailEvents;
use Mautic\EmailBundle\Event\TransportWebhookEvent;
use Mautic\EmailBundle\EventListener\AmazonSnsCallbackSubscriber;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\Model\TransportCallback;
use Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder;
use Mautic\EmailBundle\MonitoredEmail\Search\Result;
use Mautic\LeadBundle\Entity\DoNotContact as DNC;
use Mautic\LeadBundle\Entity\Lead;
use Mautic\LeadBundle\Model\DoNotContact;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class AmazonSnsCallbackSubscriberTest extends TestCase
{
    private const CERT_URL      = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-abc.pem';
    private const SUBSCRIBE_URL = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&TopicArn=arn:aws:sns:us-east-1:123456789012:mautic-ses-feedback-staging&Token=token';
    private const TOPIC_ARN     = 'arn:aws:sns:us-east-1:123456789012:mautic-ses-feedback-staging';

    private static \OpenSSLAsymmetricKey $privateKey;
    private static string $certificate;

    /**
     * @var list<string>
     */
    private array $requestedUrls = [];

    private DoNotContact&MockObject $dncModel;
    private ContactFinder&MockObject $contactFinder;

    public static function setUpBeforeClass(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        self::assertInstanceOf(\OpenSSLAsymmetricKey::class, $key);
        $csr = openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $key);
        self::assertNotFalse($csr);
        $cert = openssl_csr_sign($csr, null, $key, 1);
        self::assertNotFalse($cert);
        openssl_x509_export($cert, $pem);

        self::$privateKey  = $key;
        self::$certificate = $pem;
    }

    protected function setUp(): void
    {
        $this->dncModel      = $this->createMock(DoNotContact::class);
        $this->contactFinder = $this->createMock(ContactFinder::class);
        $this->requestedUrls = [];
    }

    public function testSubscribesToTransportWebhook(): void
    {
        self::assertSame(
            [EmailEvents::ON_TRANSPORT_WEBHOOK => 'processCallback'],
            AmazonSnsCallbackSubscriber::getSubscribedEvents()
        );
    }

    public function testIgnoresNonSnsRequests(): void
    {
        $event = $this->dispatch('{"foo":"bar"}');

        self::assertNull($event->getResponse());
        self::assertFalse($event->isPropagationStopped());
        self::assertSame([], $this->requestedUrls);
    }

    public function testIgnoresNonJsonRequests(): void
    {
        $event = $this->dispatch('not json');

        self::assertNull($event->getResponse());
    }

    public function testConfirmsSubscription(): void
    {
        $event = $this->dispatch($this->signedMessage([
            'Type'         => 'SubscriptionConfirmation',
            'Token'        => 'token',
            'Message'      => 'You have chosen to subscribe to the topic.',
            'SubscribeURL' => self::SUBSCRIBE_URL,
        ]));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
        self::assertSame([self::CERT_URL, self::SUBSCRIBE_URL], $this->requestedUrls);
    }

    public function testConfirmsSubscriptionWithSignatureVersion2(): void
    {
        $event = $this->dispatch($this->signedMessage([
            'Type'         => 'SubscriptionConfirmation',
            'Token'        => 'token',
            'Message'      => 'You have chosen to subscribe to the topic.',
            'SubscribeURL' => self::SUBSCRIBE_URL,
        ], '2'));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
        self::assertContains(self::SUBSCRIBE_URL, $this->requestedUrls);
    }

    public function testDoesNotConfirmSubscriptionOnNonSnsHost(): void
    {
        $event = $this->dispatch($this->signedMessage([
            'Type'         => 'SubscriptionConfirmation',
            'Token'        => 'token',
            'Message'      => 'You have chosen to subscribe to the topic.',
            'SubscribeURL' => 'https://sns.us-east-1.amazonaws.com.evil.example/confirm',
        ]));

        self::assertSame(Response::HTTP_BAD_REQUEST, $event->getResponse()?->getStatusCode());
        self::assertSame([self::CERT_URL], $this->requestedUrls);
    }

    public function testRejectsCertificateFromNonSnsHost(): void
    {
        $message                   = json_decode($this->signedMessage($this->bounceNotification('Permanent')), true);
        $message['SigningCertURL'] = 'https://example.com/cert.pem';

        $this->dncModel->expects(self::never())->method('addDncForContact');

        $event = $this->dispatch((string) json_encode($message));

        self::assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
        self::assertTrue($event->isPropagationStopped());
        self::assertSame([], $this->requestedUrls);
    }

    public function testRejectsTamperedMessage(): void
    {
        $message            = json_decode($this->signedMessage($this->bounceNotification('Permanent')), true);
        $message['Message'] = str_replace('bounce@simulator.amazonses.com', 'someone@example.com', $message['Message']);

        $this->dncModel->expects(self::never())->method('addDncForContact');

        $event = $this->dispatch((string) json_encode($message));

        self::assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
    }

    public function testRejectsUnknownSignatureVersion(): void
    {
        $this->dncModel->expects(self::never())->method('addDncForContact');

        $event = $this->dispatch($this->signedMessage($this->bounceNotification('Permanent'), '3'));

        self::assertSame(Response::HTTP_FORBIDDEN, $event->getResponse()?->getStatusCode());
    }

    public function testPermanentBounceAddsBouncedDnc(): void
    {
        $this->expectContactLookup('bounce@simulator.amazonses.com', 42);
        $this->dncModel->expects(self::once())
            ->method('addDncForContact')
            ->with(42, 'email', DNC::BOUNCED, 'smtp; 550 5.1.1 user unknown');

        $event = $this->dispatch($this->signedMessage($this->bounceNotification('Permanent')));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
    }

    public function testPermanentBounceFromEventPublishingAddsBouncedDnc(): void
    {
        $notification = $this->bounceNotification('Permanent');
        $decoded      = json_decode($notification['Message'], true);
        unset($decoded['notificationType']);
        $decoded['eventType'] = 'Bounce';
        unset($decoded['bounce']['bouncedRecipients'][0]['diagnosticCode']);
        $notification['Message'] = (string) json_encode($decoded);

        $this->expectContactLookup('bounce@simulator.amazonses.com', 42);
        $this->dncModel->expects(self::once())
            ->method('addDncForContact')
            ->with(42, 'email', DNC::BOUNCED, 'Permanent bounce (General)');

        $event = $this->dispatch($this->signedMessage($notification));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
    }

    public function testTransientBounceIsIgnored(): void
    {
        $this->contactFinder->expects(self::never())->method('findByAddress');
        $this->dncModel->expects(self::never())->method('addDncForContact');

        $event = $this->dispatch($this->signedMessage($this->bounceNotification('Transient')));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
    }

    public function testComplaintAddsUnsubscribedDnc(): void
    {
        $this->expectContactLookup('complaint@simulator.amazonses.com', 7);
        $this->dncModel->expects(self::once())
            ->method('addDncForContact')
            ->with(7, 'email', DNC::UNSUBSCRIBED, 'Complaint reported via Amazon SES (abuse)');

        $event = $this->dispatch($this->signedMessage([
            'Type'    => 'Notification',
            'Message' => (string) json_encode([
                'notificationType' => 'Complaint',
                'complaint'        => [
                    'complaintFeedbackType' => 'abuse',
                    'complainedRecipients'  => [['emailAddress' => 'Someone <complaint@simulator.amazonses.com>']],
                ],
                'mail' => ['destination' => ['complaint@simulator.amazonses.com']],
            ]),
        ]));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
    }

    public function testDeliveryNotificationIsAcknowledged(): void
    {
        $this->dncModel->expects(self::never())->method('addDncForContact');

        $event = $this->dispatch($this->signedMessage([
            'Type'    => 'Notification',
            'Message' => (string) json_encode(['notificationType' => 'Delivery', 'delivery' => []]),
        ]));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
    }

    public function testNonJsonNotificationIsAcknowledged(): void
    {
        $this->dncModel->expects(self::never())->method('addDncForContact');

        $event = $this->dispatch($this->signedMessage([
            'Type'    => 'Notification',
            'Subject' => 'Hello',
            'Message' => 'plain text message',
        ]));

        self::assertSame(Response::HTTP_OK, $event->getResponse()?->getStatusCode());
    }

    /**
     * @return array<string, string>
     */
    private function bounceNotification(string $bounceType): array
    {
        return [
            'Type'    => 'Notification',
            'Message' => (string) json_encode([
                'notificationType' => 'Bounce',
                'bounce'           => [
                    'bounceType'        => $bounceType,
                    'bounceSubType'     => 'General',
                    'bouncedRecipients' => [[
                        'emailAddress'   => 'bounce@simulator.amazonses.com',
                        'diagnosticCode' => 'smtp; 550 5.1.1 user unknown',
                    ]],
                ],
                'mail' => ['destination' => ['bounce@simulator.amazonses.com']],
            ]),
        ];
    }

    private function expectContactLookup(string $address, int $contactId): void
    {
        $contact = new Lead();
        $contact->setId($contactId);
        $result = new Result();
        $result->setContacts([$contact]);

        $this->contactFinder->expects(self::once())
            ->method('findByAddress')
            ->with($address)
            ->willReturn($result);
    }

    /**
     * @param array<string, string> $fields
     */
    private function signedMessage(array $fields, string $signatureVersion = '1'): string
    {
        $message = array_merge([
            'MessageId'        => 'b3f4c8a2-1111-2222-3333-444455556666',
            'TopicArn'         => self::TOPIC_ARN,
            'Timestamp'        => '2026-11-27T10:00:00.000Z',
            'SignatureVersion' => $signatureVersion,
            'SigningCertURL'   => self::CERT_URL,
        ], $fields);

        $keys = 'Notification' === $message['Type']
            ? ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type']
            : ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

        $stringToSign = '';
        foreach ($keys as $key) {
            if (isset($message[$key])) {
                $stringToSign .= $key."\n".$message[$key]."\n";
            }
        }

        openssl_sign($stringToSign, $signature, self::$privateKey, '2' === $signatureVersion ? OPENSSL_ALGO_SHA256 : OPENSSL_ALGO_SHA1);
        $message['Signature'] = base64_encode($signature);

        return (string) json_encode($message);
    }

    private function dispatch(string $content): TransportWebhookEvent
    {
        $httpClient = new MockHttpClient(function (string $method, string $url): MockResponse {
            $this->requestedUrls[] = $url;

            return self::CERT_URL === $url
                ? new MockResponse(self::$certificate)
                : new MockResponse('<ConfirmSubscriptionResponse/>');
        });

        $subscriber = new AmazonSnsCallbackSubscriber(
            new TransportCallback($this->dncModel, $this->contactFinder, $this->createMock(EmailStatModel::class)),
            $httpClient,
            new NullLogger(),
        );

        $event = new TransportWebhookEvent(new Request([], [], [], [], [], ['CONTENT_TYPE' => 'text/plain'], $content));
        $subscriber->processCallback($event);

        return $event;
    }
}
