<?php

declare(strict_types=1);

namespace MauticPlugin\LeuchtfeuerMailjetAdapterBundle\Mailer\Transport;

use Mautic\EmailBundle\Entity\EmailRepository;
use Mautic\EmailBundle\Mailer\Message\MauticMessage;
use Mautic\EmailBundle\Mailer\Transport\TokenTransportInterface;
use Mautic\EmailBundle\Mailer\Transport\TokenTransportTrait;
use Mautic\EmailBundle\Model\TransportCallback;
use Mautic\LeadBundle\Entity\DoNotContact;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\HttpTransportException;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractApiTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\DecodingExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\RedirectionExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class MailjetApiTransport extends AbstractApiTransport implements TokenTransportInterface
{
    use TokenTransportTrait;

    public const SCHEME       = 'mautic+mailjet+api';
    public const HOST         = 'api.mailjet.com';
    private const API_VERSION = '3.1';

    private const FORBIDDEN_HEADERS = [
        'Date', 'X-CSA-Complaints', 'Message-Id', 'X-MJ-StatisticsContactsListID',
        'DomainKey-Status', 'Received-SPF', 'Authentication-Results', 'Received',
        'From', 'Sender', 'Subject', 'To', 'Cc', 'Bcc', 'Reply-To', 'Return-Path', 'Delivered-To', 'DKIM-Signature',
        'X-Feedback-Id', 'X-Mailjet-Segmentation', 'List-Id', 'X-MJ-MID', 'X-MJ-ErrorMessage',
        'X-Mailjet-Debug', 'User-Agent', 'X-Mailer', 'X-MJ-WorkflowID',
    ];

    /**
     * @var callable|null
     */
    private $manipulatePayload;

    public function __construct(
        private string $user,
        private string $password,
        private bool $sandbox,
        private TransportCallback $callback,
        HttpClientInterface $client,
        EventDispatcherInterface $dispatcher,
        LoggerInterface $logger,
        private EmailRepository $emailRepository,
        ?callable $manipulateMetadata = null,
    ) {
        parent::__construct($client, $dispatcher, $logger);
        $this->manipulatePayload = $manipulateMetadata;
        $this->host              = self::HOST;
    }

    public function getMaxBatchLimit(): int
    {
        return 50;
    }

    public function __toString(): string
    {
        return sprintf(self::SCHEME.'://%s', $this->getEndpoint().($this->sandbox ? '?sandbox=true' : ''));
    }

    private function getEndpoint(): string
    {
        return $this->host.($this->port ? ':'.$this->port : '');
    }

    /**
     * @throws ClientExceptionInterface
     * @throws DecodingExceptionInterface
     * @throws RedirectionExceptionInterface
     * @throws ServerExceptionInterface
     * @throws TransportExceptionInterface
     */
    protected function doSendApi(SentMessage $sentMessage, Email $email, Envelope $envelope): ResponseInterface
    {
        try {
            $payload = $this->preparePayload($email, $envelope);

            $response = $this->sendMessage($payload);

            $this->processResponse($response, $email, $payload);
        } catch (\Exception $e) {
            throw new TransportException($e->getMessage(), $e->getCode(), $e);
        }

        return $response;
    }

    /**
     * @param array<string, array<int, array<string, array<string[]|string>|resource|string|null>>|bool> $payload
     *
     * @throws TransportExceptionInterface
     */
    private function sendMessage(array $payload): ResponseInterface
    {
        return $this->client->request(
            'POST',
            sprintf('https://%s/v%s/send', $this->getEndpoint(), self::API_VERSION),
            [
                'headers' => [
                    'Accept' => 'application/json',
                ],
                'auth_basic' => $this->user.':'.$this->password,
                'json'       => $payload,
            ]
        );
    }

    /**
     * @return array<string, array<int, array<string, mixed>>|bool>
     */
    private function preparePayload(Email $email, Envelope $envelope): array
    {
        if (!$email instanceof MauticMessage) {
            throw new TransportException(sprintf('Message must be an instance of %s', MauticMessage::class));
        }

        $metadata = $email->getMetadata();
        if (count($metadata) > 0) {
            $payload = $this->preparePayloadFromMetadata($metadata, $email, $envelope);
        } else {
            $payload = $this->preparePayloadFromTestMail($email, $envelope);
        }

        return $payload;
    }

    /**
     * @param array<string, array<string, mixed>> $metadata
     *
     * @return array<string, array<int, array<string, mixed>>|bool>
     */
    public function preparePayloadFromMetadata(array $metadata, MauticMessage $email, Envelope $envelope): array
    {
        $message     = [];
        $attachments = $this->prepareAttachments($email);
        foreach ($metadata as $leadEmail => $leadData) {
            $leadEmail = $this->cleanEmail($leadEmail);
            $to        = [
                [
                    'Email' => $leadEmail,
                    'Name'  => $leadData['name'] ?? '',
                ],
            ];
            $leadData['leadEmail'] = $leadEmail;

            $newTokens     = $this->prepareTokenFromLeadMetadata($email, $leadData);
            $emailData     = [
                'From'             => $this->formatAddress($this->getEmailFrom($email, $envelope)),
                'To'               => $to,
                'Subject'          => $email->getSubject(),
                'Attachments'      => $attachments['Attachments'],
                'TextPart'         => $email->getTextBody(),
                'HTMLPart'         => $email->getHtmlBody(),
                'TemplateLanguage' => true,
            ];

            if ([] !== $attachments['InlinedAttachments']) {
                $emailData['InlinedAttachments'] = $attachments['InlinedAttachments'];
            }

            if ([] !== $newTokens) {
                $emailData['Variables'] = $newTokens;
            }

            if ($emails = $email->getCc()) {
                $emailData['Cc'] = $this->formatAddresses($emails);
            }

            if ($emails = $email->getBcc()) {
                $emailData['Bcc'] = $this->formatAddresses($emails);
            }

            if ($emails = $this->getReplyTo($email)) {
                if (1 < $length = \count($emails)) {
                    throw new TransportException(sprintf('Mailjet\'s API only supports one Reply-To email, %d given.', $length));
                }
                $emailData['ReplyTo'] = $this->formatAddress($emails[0]);
            }

            if ($headers = $this->prepareHeaders($email)) {
                $emailData['Headers'] = $headers;
            }

            if ($leadData['hashId']) {
                $emailData['CustomID'] = $leadData['hashId'].'-'.md5($leadData['leadEmail']);
            }
            $message[] = $emailData;
        }

        if (null !== $this->manipulatePayload) {
            $message = ($this->manipulatePayload)($message);
        }

        return [
            'Messages'    => $message,
            'SandBoxMode' => $this->sandbox,
        ];
    }

    /**
     * @return array<string, array<int, array<string, mixed>>|bool>
     */
    public function preparePayloadFromTestMail(MauticMessage $email, Envelope $envelope): array
    {
        $message     = [
            'From'             => $this->formatAddress($envelope->getSender()),
            'To'               => $this->formatAddresses($this->getRecipients($email, $envelope)),
            'Subject'          => $email->getSubject(),
            'TextPart'         => $email->getTextBody(),
            'HTMLPart'         => $email->getHtmlBody(),
            'TemplateLanguage' => true,
        ];

        // Drops empty lists so the payload stays unchanged for messages without attachments.
        $message += array_filter($this->prepareAttachments($email));

        if ($headers = $this->prepareHeaders($email)) {
            $message['Headers'] = $headers;
        }

        if ($email->getLeadIdHash()) {
            $message['CustomID'] = $email->getLeadIdHash().'-'.current($email->getTo())->getAddress();
        }

        return [
            'Messages'    => [$message],
            'SandBoxMode' => $this->sandbox,
        ];
    }

    /**
     * Splits parts into regular and inline attachments. Mailjet resolves "cid:<ContentID>" in HTMLPart
     * only for entries in InlinedAttachments.
     *
     * @return array{Attachments: array<int, array<string, string|null>>, InlinedAttachments: array<int, array<string, string|null>>}
     */
    private function prepareAttachments(MauticMessage $message): array
    {
        $attachments = $inlinedAttachments = [];
        $html        = $message->getHtmlBody();
        // Complete CID values referenced in the HTML, e.g. src="cid:x", src=cid:x or url(cid:x).
        preg_match_all('/cid:([^\s"\'<>)]+)/i', is_string($html) ? $html : '', $matches);
        $cidReferences = $matches[1];
        foreach ($message->getAttachments() as $attachment) {
            $headers  = $attachment->getPreparedHeaders();
            $filename = $headers->getHeaderParameter('Content-Disposition', 'filename');

            $item = [
                'ContentType'   => $attachment->getMediaType().'/'.$attachment->getMediaSubtype(),
                'Filename'      => $filename,
                'Base64Content' => $attachment->bodyToString(),
            ];

            if ('inline' === $attachment->getDisposition()) {
                // Mautic references embedded images as "cid:<filename>". Rendering the MIME body assigns a generated
                // Content-ID to the part without rewriting getHtmlBody(), so use the Content-ID only if the HTML references it.
                $useContentId         = $attachment->hasContentId() && in_array($attachment->getContentId(), $cidReferences, true);
                $item['ContentID']    = $useContentId ? $attachment->getContentId() : $filename;
                $inlinedAttachments[] = $item;

                continue;
            }

            $attachments[] = $item;
        }

        return ['Attachments' => $attachments, 'InlinedAttachments' => $inlinedAttachments];
    }

    /**
     * @return string[]
     */
    private function formatAddress(Address $address): array
    {
        return [
            'Email' => $address->getAddress(),
            'Name'  => $address->getName(),
        ];
    }

    private function getEmailFrom(Email $email, Envelope $envelope): Address
    {
        $entityEmailFrom = '';
        $entityNameFrom  = '';

        if ($email instanceof MauticMessage) {
            $metadata = $email->getMetadata();
            $metadata = reset($metadata);
            if (isset($metadata['emailId']) && !empty($metadata['emailId'])) {
                $emailEntity     = $this->emailRepository->find($metadata['emailId']);
                $entityEmailFrom = $emailEntity->getFromAddress();
                $entityNameFrom  = $emailEntity->getFromName();
            }
        }

        $address = $envelope->getSender();
        if (empty($entityEmailFrom)) {
            $entityEmailFrom = $address->getAddress();
        }

        if (empty($entityNameFrom)) {
            $entityNameFrom = $address->getName();
        }

        return new Address($entityEmailFrom, $entityNameFrom);
    }

    /**
     * @return array<int, Address>
     */
    private function getReplyTo(Email $email): array
    {
        if ($email instanceof MauticMessage) {
            $metadata = $email->getMetadata();
            $metadata = reset($metadata);
            if (isset($metadata['emailId']) && !empty($metadata['emailId'])) {
                $emailEntity   = $this->emailRepository->find($metadata['emailId']);
                $entityReplyTo = $emailEntity->getReplyToAddress();
                if (!empty($entityReplyTo)) {
                    $entityReplyTo = explode(',', $entityReplyTo);

                    return array_map(fn ($email): Address => new Address($email), $entityReplyTo);
                }
            }
        }

        return $email->getReplyTo();
    }

    /**
     * @param Address[] $addresses
     *
     * @return array<int, string[]>
     */
    private function formatAddresses(array $addresses): array
    {
        return array_map($this->formatAddress(...), $addresses);
    }

    /**
     * @return string[]
     */
    private function prepareHeaders(MauticMessage $message): array
    {
        $headers = [];
        foreach ($message->getHeaders()->all() as $header) {
            if (\in_array($header->getName(), self::FORBIDDEN_HEADERS, true)) {
                continue;
            }

            $headers[$header->getName()] = $header->getBodyAsString();
        }

        return $headers;
    }

    /**
     * @param array<string, array<int, array<string, array<string[]|string>|resource|string|null>>|bool> $message
     *
     * @throws RedirectionExceptionInterface
     * @throws DecodingExceptionInterface
     * @throws ClientExceptionInterface
     * @throws TransportExceptionInterface
     * @throws ServerExceptionInterface
     */
    private function processResponse(ResponseInterface $response, Email $email, array $message = []): void
    {
        $statusCode = $response->getStatusCode();
        $result     = $response->toArray(false);

        if (200 !== $statusCode) {
            $errorDetails = '';
            $errors       = $result['Messages'][0]['Errors'] ?? [$result];
            foreach ($errors as $error) {
                $errorDetails .= sprintf(
                    '"%s%s (code %s)"',
                    !empty($error['ErrorRelatedTo']) ? 'Related to properties {'.implode(', ', $error['ErrorRelatedTo']).'}:' : '',
                    $error['ErrorMessage'],
                    $error['StatusCode']
                ).PHP_EOL;
            }

            $errorMessage = sprintf('Unable to send an email: %s', $errorDetails);

            $this->getLogger()->error($errorMessage);

            $emailAddress = $message['Messages'][0]['To'][0]['Email'];

            \assert($email instanceof MauticMessage);
            $metadata = $email->getMetadata();

            if (isset($metadata[$emailAddress]['leadId'])) {
                $emailId = !empty($metadata[$emailAddress]['emailId']) ? (int) $metadata[$emailAddress]['emailId'] : null;
                $this->callback->addFailureByContactId(
                    (int) $metadata[$emailAddress]['leadId'],
                    $errorMessage,
                    DoNotContact::BOUNCED,
                    $emailId
                );
            }

            throw new HttpTransportException($errorMessage, $response);
        }
    }

    /**
     * @param array<string, mixed> $leadMetadata
     *
     * @return array<string, string>
     */
    private function prepareTokenFromLeadMetadata(Email $email, array $leadMetadata): array
    {
        $retTokens = [];
        $tokens    = (!empty($leadMetadata['tokens'])) ? $leadMetadata['tokens'] : [];

        foreach ($tokens as $token => $value) {
            $newToken             = strtoupper(preg_replace('/[^a-z0-9]+/i', '', $token));
            $retTokens[$newToken] = $value;
        }

        // Replace tokens in subject, TextPart, and HTMLPart
        $subject  = $email->getSubject();
        $textPart = $email->getTextBody();
        $htmlPart = $email->getHtmlBody();

        foreach ($tokens as $token => $value) {
            $mailjetToken = '{{var:'.strtoupper(preg_replace('/[^a-z0-9]+/i', '', $token)).'}}';
            $subject      = str_replace($token, $mailjetToken, $subject);
            $textPart     = str_replace($token, $mailjetToken, $textPart);
            $htmlPart     = str_replace($token, $mailjetToken, $htmlPart);
        }

        $email->subject($subject);
        $email->text($textPart);
        $email->html($htmlPart);

        return $retTokens;
    }

    private function cleanEmail(string $email): string
    {
        return preg_replace('/\+\d+/', '', $email) ?? $email;
    }
}
