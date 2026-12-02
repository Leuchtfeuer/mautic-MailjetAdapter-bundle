<?php

declare(strict_types=1);

namespace MauticPlugin\LeuchtfeuerMailjetAdapterBundle\Tests\Unit\Mailer\Transport;

use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Model\EmailStatModel;
use Mautic\EmailBundle\Model\TransportCallback;
use Mautic\EmailBundle\MonitoredEmail\Search\ContactFinder;
use Mautic\LeadBundle\Model\DoNotContact;
use MauticPlugin\LeuchtfeuerMailjetAdapterBundle\Mailer\Transport\MailjetApiTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Part\DataPart;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class MailjetApiTransportTest extends TestCase
{
    /**
     * @var MockObject&HttpClientInterface
     */
    private MockObject $httpClientMock;
    private MailjetApiTransport $transport;
    /**
     * @var MockObject&SentMessage
     */
    private MockObject $sentMessageMock;
    /**
     * @var MockObject&ResponseInterface
     */
    private MockObject $responseMock;
    /**
     * @var MockObject&Envelope
     */
    private MockObject $envelopeMock;

    protected function setUp(): void
    {
        $this->httpClientMock        = $this->createMock(HttpClientInterface::class);
        $this->sentMessageMock       = $this->createMock(SentMessage::class);
        $this->responseMock          = $this->createMock(ResponseInterface::class);
        $this->envelopeMock          = $this->createMock(Envelope::class);

        $transportCallback = new TransportCallback(
            $this->createStub(DoNotContact::class),
            $this->createStub(ContactFinder::class),
            $this->createStub(EmailStatModel::class)
        );

        $this->transport = new MailjetApiTransport(
            'user',
            'pass',
            true,
            $transportCallback,
            $this->httpClientMock,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(EmailRepository::class)
        );
    }

    public function testSendEmailWhenEmailIsNotMauticMessage(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Message must be an instance of '.MauticMessage::class);

        $mauticMessage = $this->createStub(Email::class);

        $this->httpClientMock
            ->method('request')
            ->willReturn($this->responseMock);

        $response = $this->invokeInaccessibleMethod(
            $this->transport,
            'doSendApi',
            [
                $this->sentMessageMock,
                $mauticMessage,
                $this->envelopeMock,
            ]
        );

        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    public function testSendEmailWithMoreThanOneReplyToAddressIsPresent(): void
    {
        $this->expectException(TransportException::class);
        $this->expectExceptionMessage('Mailjet\'s API only supports one Reply-To email, 3 given.');

        $mauticMessage = $this->getMauticMessage();
        $mauticMessage->addReplyTo('reply1@mautic.com', 'reply2@mautic.com');

        $this->envelopeMock
            ->method('getSender')
            ->willReturn(new Address('from@mautic.com', 'From Name'));
        $this->envelopeMock
            ->method('getRecipients')
            ->willReturn([new Address('to@mautic.com', 'To Name')]);

        $this->httpClientMock
            ->method('request')
            ->willReturn($this->responseMock);

        $response = $this->invokeInaccessibleMethod(
            $this->transport,
            'doSendApi',
            [
                $this->sentMessageMock,
                $mauticMessage,
                $this->envelopeMock,
            ]
        );

        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    public function testSendEmail(): void
    {
        $mauticMessage = $this->getMauticMessage();

        $this->sentMessageMock
            ->method('getOriginalMessage')
            ->willReturn($mauticMessage);
        $this->responseMock
            ->method('getStatusCode')
            ->willReturn(200);

        $this->envelopeMock
            ->method('getSender')
            ->willReturn(new Address('from@mautic.com', 'From Name'));
        $this->envelopeMock
            ->method('getRecipients')
            ->willReturn([new Address('to@mautic.com', 'To Name')]);

        $this->httpClientMock
            ->method('request')
            ->willReturn($this->responseMock);

        $response = $this->invokeInaccessibleMethod(
            $this->transport,
            'doSendApi',
            [
                $this->sentMessageMock,
                $mauticMessage,
                $this->envelopeMock,
            ]
        );

        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    /**
     * @param array<string, int|string|mixed> $data
     * @param string[]                        $expected
     */
    #[DataProvider('dataForSendEmailWhenErrorInData')]
    public function testSendEmailWhenErrorInData(array $data, array $expected): void
    {
        $this->expectException($expected['exceptionClass']);
        $this->expectExceptionMessage($expected['exceptionMessage']);

        $mauticMessage = $this->getMauticMessage();

        $this->sentMessageMock
            ->method('getOriginalMessage')
            ->willReturn($mauticMessage);

        $this->responseMock
            ->method('toArray')
            ->willReturn($data['body']);

        $this->responseMock
            ->method('getStatusCode')
            ->willReturn(400);

        $this->envelopeMock
            ->method('getSender')
            ->willReturn(new Address('from@mautic.com', 'From Name'));
        $this->envelopeMock
            ->method('getRecipients')
            ->willReturn([new Address('to@mautic.com', 'To Name')]);

        $this->httpClientMock
            ->method('request')
            ->willReturn($this->responseMock);

        $response = $this->invokeInaccessibleMethod(
            $this->transport,
            'doSendApi',
            [
                $this->sentMessageMock,
                $mauticMessage,
                $this->envelopeMock,
            ]
        );

        $this->assertInstanceOf(ResponseInterface::class, $response);
    }

    /**
     * @return iterable<string, array<int, array<string, mixed>>>
     */
    public static function dataForSendEmailWhenErrorInData(): iterable
    {
        yield 'When email is without text and html' => [
            [
                'body' => json_decode('{"Messages": [{"Status": "error","Errors": [{"ErrorCode": "","StatusCode": 400,"ErrorMessage": "At least \"HTMLPart\", \"TextPart\" or \"TemplateID\" must be provided.","ErrorRelatedTo": ["TextPart","HTMLPart","TemplateID"]}]}]}', true),
            ],
            [
                'exceptionClass'   => TransportException::class,
                'exceptionMessage' => 'Unable to send an email: "Related to properties {TextPart, HTMLPart, TemplateID}:At least "HTMLPart", "TextPart" or "TemplateID" must be provided. (code 400)',
            ],
        ];

        yield 'When requested json has errors.' => [
            [
                'body' => json_decode('{"ErrorIdentifier":"","ErrorCode":"","StatusCode":400,"ErrorMessage":"Malformed JSON, please review the syntax and properties types."}', true),
            ],
            [
                'exceptionClass'   => TransportException::class,
                'exceptionMessage' => 'Unable to send an email: "Malformed JSON, please review the syntax and properties types. (code 400)',
            ],
        ];
    }

    public function testPayloadFromMetadataSendsEmbeddedImagesAsInlinedAttachments(): void
    {
        $email = $this->getMessageWithAttachments();
        $email->addMetadata('to@mautic.com', ['name' => 'To Name', 'hashId' => '1234']);

        $payload = $this->transport->preparePayloadFromMetadata($email->getMetadata(), $email, $this->getEnvelope());

        $this->assertCount(1, $payload['Messages']);
        $this->assertAttachmentsPayload($payload['Messages'][0]);
    }

    public function testPayloadFromMetadataHasNoInlinedAttachmentsWithoutEmbeddedImages(): void
    {
        $email = $this->getMauticMessage();
        $email->attach('file content', 'file.txt', 'text/plain');

        $payload = $this->transport->preparePayloadFromMetadata($email->getMetadata(), $email, $this->getEnvelope());

        $this->assertCount(1, $payload['Messages'][0]['Attachments']);
        $this->assertArrayNotHasKey('InlinedAttachments', $payload['Messages'][0]);
    }

    public function testPayloadFromTestMailSendsAttachmentsAndEmbeddedImages(): void
    {
        $payload = $this->transport->preparePayloadFromTestMail($this->getMessageWithAttachments(), $this->getEnvelope());

        $this->assertAttachmentsPayload($payload['Messages'][0]);
    }

    public function testPayloadFromTestMailWithoutAttachmentsHasNoAttachmentKeys(): void
    {
        $email = new MauticMessage();
        $email->to(new Address('to@mautic.com'));
        $email->html('<p>No attachments</p>');

        $message = $this->transport->preparePayloadFromTestMail($email, $this->getEnvelope())['Messages'][0];

        $this->assertArrayNotHasKey('Attachments', $message);
        $this->assertArrayNotHasKey('InlinedAttachments', $message);
    }

    public function testEmbeddedImageWithExplicitContentIdUsesIt(): void
    {
        $email = new MauticMessage();
        $email->to(new Address('to@mautic.com'));
        $email->html('<img src="cid:logo@mautic.test">');
        $email->addPart((new DataPart('image', 'logo.png', 'image/png'))->asInline()->setContentId('logo@mautic.test'));

        $message = $this->transport->preparePayloadFromTestMail($email, $this->getEnvelope())['Messages'][0];

        $this->assertSame('logo@mautic.test', $message['InlinedAttachments'][0]['ContentID']);
        $this->assertSame('logo.png', $message['InlinedAttachments'][0]['Filename']);
    }

    public function testContentIdThatIsOnlyAPrefixOfAReferenceIsNotUsed(): void
    {
        $email = new MauticMessage();
        $email->to(new Address('to@mautic.com'));
        $email->html('<img src="cid:logo.png"><img src=\'cid:logo@example.com.au\'>');
        $email->addPart((new DataPart('image 1', 'logo.png', 'image/png'))->asInline()->setContentId('logo@example.com'));
        $email->addPart((new DataPart('image 2', 'other.png', 'image/png'))->asInline()->setContentId('logo@example.com.au'));

        $inlined = $this->transport->preparePayloadFromTestMail($email, $this->getEnvelope())['Messages'][0]['InlinedAttachments'];

        $this->assertSame('logo.png', $inlined[0]['ContentID']);
        $this->assertSame('logo@example.com.au', $inlined[1]['ContentID']);
    }

    /**
     * Rendering the MIME body assigns a generated Content-ID to the shared inline part, but leaves
     * getHtmlBody() referencing "cid:<filename>". The payload must still match the outgoing HTML.
     */
    public function testSendAfterMimeRenderKeepsContentIdReferencedByHtml(): void
    {
        $requestBody = null;
        $transport   = $this->createTransportWithHttpClient(new MockHttpClient(
            function (string $method, string $url, array $options) use (&$requestBody): MockResponse {
                $requestBody = $options['body'];

                return new MockResponse('{"Messages":[{"Status":"success"}]}', ['http_code' => 200]);
            }
        ));

        $email = $this->getMessageWithAttachments();
        $email->from(new Address('from@mautic.com', 'From Name'));
        $email->addMetadata('to@mautic.com', ['name' => 'To Name', 'hashId' => '1234']);
        $email->toString();

        $inlinePart = $email->getAttachments()[0];
        $this->assertTrue($inlinePart->hasContentId(), 'Rendering should assign a generated Content-ID.');
        $this->assertStringEndsWith('@symfony', $inlinePart->getContentId());

        $transport->send($email, $this->getEnvelope());

        $this->assertIsString($requestBody);
        $payload = json_decode($requestBody, true);
        $this->assertAttachmentsPayload($payload['Messages'][0]);
    }

    /**
     * @param array<string, mixed> $message
     */
    private function assertAttachmentsPayload(array $message): void
    {
        $this->assertSame([
            [
                'ContentType'   => 'text/plain',
                'Filename'      => 'file.txt',
                'Base64Content' => base64_encode('file content'),
            ],
        ], $message['Attachments']);

        $this->assertSame([
            [
                'ContentType'   => 'image/png',
                'Filename'      => 'abc123.png',
                'Base64Content' => base64_encode('image content'),
                'ContentID'     => 'abc123.png',
            ],
        ], $message['InlinedAttachments']);

        // The HTML reference must match the ContentID, otherwise Mailjet cannot resolve the image.
        $this->assertStringContainsString('src="cid:abc123.png"', (string) $message['HTMLPart']);
    }

    /**
     * Mirrors MailHelper::convertEmbedImages(): inline part named "<md5>.<ext>" and HTML referencing "cid:<md5>.<ext>".
     */
    private function getMessageWithAttachments(): MauticMessage
    {
        $email = new MauticMessage();
        $email->to(new Address('to@mautic.com', 'To Name'));
        $email->subject('Subject');
        $email->html('<p><img src="cid:abc123.png"></p>');
        $email->embed('image content', 'abc123.png', 'image/png');
        $email->attach('file content', 'file.txt', 'text/plain');

        return $email;
    }

    private function createTransportWithHttpClient(HttpClientInterface $httpClient): MailjetApiTransport
    {
        return new MailjetApiTransport(
            'user',
            'pass',
            true,
            new TransportCallback(
                $this->createStub(DoNotContact::class),
                $this->createStub(ContactFinder::class),
                $this->createStub(EmailStatModel::class)
            ),
            $httpClient,
            $this->createStub(EventDispatcherInterface::class),
            $this->createStub(LoggerInterface::class),
            $this->createStub(EmailRepository::class)
        );
    }

    private function getEnvelope(): Envelope
    {
        return new Envelope(new Address('from@mautic.com', 'From Name'), [new Address('to@mautic.com', 'To Name')]);
    }

    /**
     * @param array<mixed> $args
     *
     * @throws \ReflectionException
     */
    private function invokeInaccessibleMethod(object $object, string $methodName, array $args = []): mixed
    {
        $reflection = new \ReflectionClass($object::class);
        $method     = $reflection->getMethod($methodName);

        return $method->invokeArgs($object, $args);
    }

    private function getMauticMessage(): MauticMessage
    {
        $mauticMessage = new MauticMessage();
        $mauticMessage->to(new Address('from@mautic.com', 'From Name'));
        $mauticMessage->replyTo(new Address('reply@mautic.com', 'Reply To Name'));
        $mauticMessage->to(new Address('to@mautic.com', 'To Name'));
        $mauticMessage->cc(new Address('cc@mautic.com', 'CC Name'));
        $mauticMessage->bcc(new Address('bcc@mautic.com', 'BCC Name'));
        $mauticMessage->updateLeadIdHash('LeadHash');
        $mauticMessage->addMetadata('to@mautic.com', ['leadId' => '123']);
        $mauticMessage->subject('abc');
        $mauticMessage->addMetadata('to@mautic.com', ['hashId' => '1234']);

        return $mauticMessage;
    }
}
