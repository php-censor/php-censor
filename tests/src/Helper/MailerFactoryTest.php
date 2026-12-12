<?php

declare(strict_types=1);

namespace Tests\PHPCensor\Helper;

use PHPCensor\Helper\MailerFactory;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Transport\SendmailTransport;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;
use Symfony\Component\Mailer\Transport\Smtp\Stream\SocketStream;

/**
 * Unit tests for the MailerFactory class.
 *
 * @author Dan Cryer <dan@block8.co.uk>
 *
 * @internal
 */
#[CoversNothing]
class MailerFactoryTest extends TestCase
{
    private const array CONFIG = [
        'smtp_address' => 'mail.example.com',
        'smtp_port' => 225,
        'smtp_encryption' => 'tls',
        'smtp_username' => 'php-censor-user',
        'smtp_password' => 'php-censor-password',
        'default_mailto_address' => 'admin@php-censor.local',
    ];

    public function testExecuteTestGetMailConfig(): void
    {
        $factory = new MailerFactory(['email_settings' => self::CONFIG]);

        foreach (self::CONFIG as $key => $value) {
            $this->assertSame($value, $factory->getMailConfig($key));
        }
    }

    public function testExecuteTestGetMailConfigDefaults(): void
    {
        $factory = new MailerFactory([]);

        $this->assertSame('', $factory->getMailConfig('smtp_address'));
        $this->assertSame('25', $factory->getMailConfig('smtp_port'));
        $this->assertNull($factory->getMailConfig('smtp_encryption'));
        $this->assertNull($factory->getMailConfig('default_mailto_address'));
    }

    public function testExecuteTestSendmailTransportWithoutSmtpAddress(): void
    {
        $factory = new MailerFactory(['email_settings' => ['smtp_address' => '']]);

        $this->assertInstanceOf(SendmailTransport::class, $factory->getTransport());
    }

    public function testExecuteTestSmtpTransport(): void
    {
        $factory = new MailerFactory(['email_settings' => self::CONFIG]);
        $transport = $factory->getTransport();

        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        $stream = $transport->getStream();
        $this->assertInstanceOf(SocketStream::class, $stream);
        $this->assertSame(self::CONFIG['smtp_address'], $stream->getHost());
        $this->assertSame(self::CONFIG['smtp_port'], $stream->getPort());
        $this->assertSame(self::CONFIG['smtp_username'], $transport->getUsername());
        $this->assertSame(self::CONFIG['smtp_password'], $transport->getPassword());
    }

    #[DataProvider('provideExecuteTestSmtpEncryptionCases')]
    public function testExecuteTestSmtpEncryption(
        ?string $encryption,
        bool $implicitTls,
        bool $autoTls,
        bool $requireTls,
    ): void {
        $factory = new MailerFactory(['email_settings' => [
            'smtp_address' => 'mail.example.com',
            'smtp_port' => 587,
            'smtp_encryption' => $encryption,
        ]]);

        $transport = $factory->getTransport();
        $this->assertInstanceOf(EsmtpTransport::class, $transport);

        $stream = $transport->getStream();
        $this->assertInstanceOf(SocketStream::class, $stream);
        $this->assertSame($implicitTls, $stream->isTLS());
        $this->assertSame($autoTls, $transport->isAutoTls());
        $this->assertSame($requireTls, $transport->isTlsRequired());
        $this->assertSame(587, $stream->getPort());
    }

    /**
     * @return array<string, array{0: string|null, 1: bool, 2: bool, 3: bool}>
     */
    public static function provideExecuteTestSmtpEncryptionCases(): iterable
    {
        // encryption => [implicit TLS, STARTTLS allowed, STARTTLS required]
        return [
            'ssl' => ['ssl', true, true, false],
            'SSL' => ['SSL', true, true, false],
            'tls' => ['tls', false, true, true],
            'none' => [null, false, false, false],
        ];
    }
}
