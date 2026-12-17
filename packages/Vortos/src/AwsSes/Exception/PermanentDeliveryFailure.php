<?php

declare(strict_types=1);

namespace Vortos\AwsSes\Exception;

/**
 * A send that no retry can deliver: the address is blocked, malformed, or SES rejected the message
 * itself. The outbox stops at once instead of retrying for hours and reaching the same answer.
 */
interface PermanentDeliveryFailure extends \Throwable
{
}
