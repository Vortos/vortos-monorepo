<?php

declare(strict_types=1);

namespace Vortos\AwsSes\Exception;

/** SES refused this message or this address (MessageRejected, InvalidParameterValue): resending is pointless. */
final class RejectedEmailException extends MailSendException implements PermanentDeliveryFailure
{
}
