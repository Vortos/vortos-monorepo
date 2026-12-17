<?php

declare(strict_types=1);

namespace Vortos\Payments\Event;

/**
 * What a gateway is telling us happened to money, in one vocabulary for every gateway.
 *
 * Each gateway's adapter maps its own codes onto these, so nothing past the adapter ever
 * reads a PayHere status code or a Paddle event name. That is what makes a gateway
 * replaceable: a new one is a new mapping, not a change to whatever books the money.
 */
enum PaymentEventKind: string
{
    /** Started but not cleared (a method that settles later). Neither paid nor failed. */
    case Pending = 'pending';

    /** The money was collected. */
    case Settled = 'settled';

    /** One attempt was declined, but the checkout is still open and the payer may try again. */
    case Declined = 'declined';

    /** The checkout ended without collecting anything. */
    case Failed = 'failed';

    /** The payer abandoned the checkout. Nothing was collected. */
    case Cancelled = 'cancelled';

    /** Money we collected went back to the payer at our (or the organiser's) request. */
    case Refunded = 'refunded';

    /** The payer's bank took the money back (a dispute). */
    case ChargedBack = 'charged_back';

    /** A refund we asked for was turned down; nothing moved. */
    case RefundDeclined = 'refund_declined';

    /** A dispute was decided in our favour and the money came back to us. */
    case ChargebackReversed = 'chargeback_reversed';

    /** Money that was ours has left: the books must go down by the event's amount. */
    public function returnsMoney(): bool
    {
        return $this === self::Refunded || $this === self::ChargedBack;
    }

    /** The checkout is over and nothing was collected. */
    public function endsUnpaid(): bool
    {
        return $this === self::Failed || $this === self::Cancelled;
    }
}
