<?php

declare(strict_types=1);

namespace Vortos\Payments\Enum;

/**
 * Whether a charge moved real money.
 *
 * Every processor keeps two separate accounts: a live one that moves money and a test one
 * (sandbox) that only pretends to. A charge belongs to the account that opened it for its whole
 * life: its settlement, refunds and disputes come from that same account. So the environment is
 * read once, when the charge is opened, and travels with the payment from then on. Books,
 * payouts and reports take only live money; a test payment is still a payment for every other
 * purpose (it settles, sends its emails, marks what it paid for as paid) so a deployment on a
 * test account can be tried end to end.
 */
enum PaymentEnvironment: string
{
    case Live = 'live';
    case Test = 'test';

    public function movesMoney(): bool
    {
        return $this === self::Live;
    }
}
