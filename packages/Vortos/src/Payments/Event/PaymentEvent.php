<?php

declare(strict_types=1);

namespace Vortos\Payments\Event;

use Vortos\Payments\ValueObject\Money;

/**
 * One verified gateway notification, in the gateway-neutral shape.
 *
 * Built only by a gateway adapter, and only from a notification whose signature that
 * adapter has already verified. Everything after the adapter (matching it to the payment
 * we opened, checking the amount, booking it) depends on this and never on the gateway.
 *
 * ── The two identities ────────────────────────────────────────────────────
 * `reference` is ours: the id we gave the gateway when we opened the checkout. It is on
 * every notification about the charge itself. Some notifications about money going back
 * (a Paddle adjustment) name only the gateway's own transaction, so `reference` may be
 * null and `gatewayTransactionId` is what identifies the charge. At least one is always
 * present.
 */
final readonly class PaymentEvent
{
    public function __construct(
        /** The gateway's id, as {@see \Vortos\Payments\Contract\GatewayInterface::id()} gives it. */
        public string             $gateway,
        public PaymentEventKind   $kind,
        /** Our checkout reference, when the notification carries it. */
        public ?string            $reference,
        /** The gateway's id for the charge, when it has made one. */
        public ?string            $gatewayTransactionId,
        /**
         * For a settlement: what was collected. For money going back: how much went back.
         * For anything else: whatever the gateway reported, informational only.
         * Never negative (Money refuses it): the kind says which way the money went.
         */
        public Money              $amount,
        /** The gateway's id for this refund or dispute, when it names one. */
        public ?string            $gatewayRefundId = null,
        /** When the gateway says it happened; our receipt time when it does not say. */
        public \DateTimeImmutable $occurredAt = new \DateTimeImmutable(),
        /** The gateway's own words, for a person reading the record. */
        public ?string            $message = null,
        /**
         * The id of the merchant account whose credentials verified this notification, on a rail that
         * can hold several; null on a rail with one. A reader must check it is the account the checkout
         * was opened on ({@see \Vortos\Payments\ValueObject\ChargeResult::$account}), or one seller
         * holding their own account's secret could report another's checkout as paid.
         */
        public ?string            $account = null,
    ) {
        if (trim($gateway) === '') {
            throw new \InvalidArgumentException('A payment event must name its gateway.');
        }

        if (self::blank($reference) && self::blank($gatewayTransactionId)) {
            throw new \InvalidArgumentException(
                'A payment event needs our reference or the gateway\'s transaction id; with neither there is nothing to match it to.'
            );
        }
    }

    private static function blank(?string $value): bool
    {
        return $value === null || trim($value) === '';
    }
}
