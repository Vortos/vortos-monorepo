<?php

declare(strict_types=1);

namespace Vortos\Paddle\ValueObject;

/**
 * Every action Paddle sends on an adjustment.
 *
 * All of them are listed, not only the ones this package acts on: Adjustment::fromSdk()
 * reads them with from(), and a chargeback, which Paddle does send, used to throw there.
 */
enum AdjustmentAction: string
{
    case Refund            = 'refund';
    case Credit            = 'credit';
    case CreditReverse     = 'credit_reverse';
    case Chargeback        = 'chargeback';
    case ChargebackReverse = 'chargeback_reverse';
    case ChargebackWarning = 'chargeback_warning';
}
