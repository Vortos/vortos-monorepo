<?php

declare(strict_types=1);

namespace Vortos\AwsSes\Exception;

class MailSendException extends \RuntimeException
{
    /** SES error codes that say this message or address will never be accepted. */
    private const PERMANENT = ['MessageRejected', 'InvalidParameterValue'];

    public static function fromSesError(string $errorCode, string $message, ?\Throwable $previous = null): self
    {
        $class = in_array($errorCode, self::PERMANENT, true) ? RejectedEmailException::class : self::class;

        return new $class(
            sprintf('AWS SES send failed [%s]: %s', $errorCode, $message),
            0,
            $previous,
        );
    }

    public static function bothRegionsUnavailable(): self
    {
        return new self('Email delivery failed: both primary and fallback SES regions are unavailable.');
    }

    public static function noFromAddress(): self
    {
        return new self('Cannot send email: no from address configured. Set SES_FROM_ADDRESS or call Email::from().');
    }
}
