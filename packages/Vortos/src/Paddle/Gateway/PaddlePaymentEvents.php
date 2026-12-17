<?php

declare(strict_types=1);

namespace Vortos\Paddle\Gateway;

use Vortos\Paddle\ValueObject\AdjustmentAction;
use Vortos\Paddle\ValueObject\AdjustmentStatus;
use Vortos\Paddle\Webhook\Event\PaddleWebhookEvent;
use Vortos\Payments\Event\PaymentEvent;
use Vortos\Payments\Event\PaymentEventKind;
use Vortos\Payments\Exception\UnreadableNotificationException;
use Vortos\Payments\ValueObject\Money;

/**
 * Paddle's adapter to the gateway-neutral {@see PaymentEvent}.
 *
 * Reads only notifications the Paddle webhook has already verified. Returns null for any
 * notification that says nothing about money moving on a charge (a customer update, a
 * chargeback warning, a credit note), so a caller can hand it every event and act on what
 * comes back.
 *
 * ── Our reference ─────────────────────────────────────────────────────────
 * {@see PaddleGateway::createCharge()} puts it in custom_data when it creates the
 * transaction on the server, so the payer's browser never holds it and cannot change it.
 * A transaction Paddle made on its own (a subscription renewal) has none, and comes back
 * with a null reference and its transaction id.
 */
final class PaddlePaymentEvents
{
    private const TRANSACTION_KINDS = [
        'transaction.completed'      => PaymentEventKind::Settled,
        'transaction.payment_failed' => PaymentEventKind::Declined,
        'transaction.canceled'       => PaymentEventKind::Cancelled,
    ];

    public static function from(PaddleWebhookEvent $event): ?PaymentEvent
    {
        // Subscription billing (a purchase, a renewal, a refund of either) is the billing module's,
        // answered through its own handlers. Left out here, so that money news this adapter does
        // hand over is always about a one-off charge, and one nobody can match is worth a person.
        if (self::string($event->data['subscription_id'] ?? null) !== null) {
            return null;
        }

        if (isset(self::TRANSACTION_KINDS[$event->eventType])) {
            return self::transaction($event, self::TRANSACTION_KINDS[$event->eventType]);
        }

        if ($event->eventType === 'adjustment.created' || $event->eventType === 'adjustment.updated') {
            return self::adjustment($event);
        }

        return null;
    }

    private static function transaction(PaddleWebhookEvent $event, PaymentEventKind $kind): ?PaymentEvent
    {
        $id = self::string($event->data['id'] ?? null);
        if ($id === null) {
            return null;
        }

        $custom    = $event->data['custom_data'] ?? null;
        $reference = is_array($custom) ? self::string($custom['reference'] ?? null) : null;
        $totals    = $event->data['details']['totals'] ?? [];
        $currency  = self::string(is_array($totals) ? ($totals['currency_code'] ?? null) : null)
            ?? self::string($event->data['currency_code'] ?? null);

        $amount = self::beforeTax(is_array($totals) ? $totals : [], $currency, $event, self::taxIncludedInPrice($event->data['items'] ?? null));

        return new PaymentEvent(
            gateway:              PaddleGateway::ID,
            kind:                 $kind,
            reference:            $reference,
            gatewayTransactionId: $id,
            amount:               $amount,
            occurredAt:           self::date($event->data['updated_at'] ?? null) ?? $event->occurredAt,
        );
    }

    private static function adjustment(PaddleWebhookEvent $event): ?PaymentEvent
    {
        $action = AdjustmentAction::tryFrom((string) ($event->data['action'] ?? ''));
        $status = AdjustmentStatus::tryFrom((string) ($event->data['status'] ?? ''));

        $kind = match (true) {
            $action === AdjustmentAction::Refund && $status === AdjustmentStatus::Approved => PaymentEventKind::Refunded,
            $action === AdjustmentAction::Refund && $status === AdjustmentStatus::Rejected => PaymentEventKind::RefundDeclined,
            // Paddle creates a chargeback already decided: the bank has taken the money.
            $action === AdjustmentAction::Chargeback        => PaymentEventKind::ChargedBack,
            $action === AdjustmentAction::ChargebackReverse => PaymentEventKind::ChargebackReversed,
            default                                         => null,
        };

        $adjustmentId  = self::string($event->data['id'] ?? null);
        $transactionId = self::string($event->data['transaction_id'] ?? null);

        if ($kind === null || $adjustmentId === null || $transactionId === null) {
            return null;
        }

        // What went back of the price we charged. The tax refunded with it was never ours: Paddle,
        // as merchant of record, had collected it on top and refunds it from its own share.
        $totals = $event->data['totals'] ?? [];
        $amount = self::beforeTax(is_array($totals) ? $totals : [], self::string($event->data['currency_code'] ?? null), $event, false);

        return new PaymentEvent(
            gateway:              PaddleGateway::ID,
            kind:                 $kind,
            reference:            null,
            gatewayTransactionId: $transactionId,
            amount:               $amount,
            gatewayRefundId:      $adjustmentId,
            // When the money moved, not when the notification reached us: a retry a day
            // later must not date the refund to the retry.
            occurredAt:           self::date($event->data['created_at'] ?? null) ?? $event->occurredAt,
            message:              self::string($event->data['reason'] ?? null),
        );
    }

    /**
     * The amount in the terms we asked for: the price, without the sales tax Paddle adds on top.
     *
     * Paddle is the merchant of record. With prices taxed on top ("external", how this account is
     * set), a buyer in a VAT country pays price + tax and `total` carries both; the tax is Paddle's
     * to remit, never ours, so comparing `total` with what we asked would set aside every taxed
     * payment. With tax inside the price ("internal") the price is `total` itself.
     *
     * @param array<mixed> $totals
     */
    private static function beforeTax(array $totals, ?string $currency, PaddleWebhookEvent $event, bool $taxInsidePrice): Money
    {
        $total = self::money($totals['total'] ?? null, $currency, $event);
        if ($taxInsidePrice || !array_key_exists('tax', $totals) || $totals['tax'] === null) {
            return $total;
        }

        $tax = self::money($totals['tax'], $currency, $event);
        if ($tax->minorUnits > $total->minorUnits) {
            throw UnreadableNotificationException::for(PaddleGateway::ID, $event->eventType . ' reports more tax than its total', $event->eventId);
        }

        return Money::fromMinor($total->minorUnits - $tax->minorUnits, $total->currency);
    }

    /**
     * True when the transaction's prices already include their tax (Paddle tax mode "internal").
     *
     * Every price this framework creates says "external" (ImmediateTransactionService), so for our
     * own charges tax is always on top and a refund's tax is taken off the same way; an adjustment
     * carries no tax mode of its own to read.
     */
    private static function taxIncludedInPrice(mixed $items): bool
    {
        if (!is_array($items)) {
            return false;
        }
        foreach ($items as $item) {
            if (is_array($item) && is_array($item['price'] ?? null) && ($item['price']['tax_mode'] ?? null) === 'internal') {
                return true;
            }
        }

        return false;
    }

    /**
     * Paddle sends every amount as a string of minor units.
     *
     * Thrown, not skipped, when it cannot be read: this is a verified notification about
     * money, and dropping it would lose a payment without a trace. Thrown, the inbox retries
     * it and then dead-letters it where someone sees it.
     */
    private static function money(mixed $minor, ?string $currency, PaddleWebhookEvent $event): Money
    {
        if ($currency === null || !(is_string($minor) || is_int($minor)) || preg_match('/^\d+$/', (string) $minor) !== 1) {
            throw UnreadableNotificationException::for(PaddleGateway::ID, $event->eventType . ' has no readable amount and currency', $event->eventId);
        }

        return Money::fromMinor((int) $minor, strtoupper($currency));
    }

    private static function string(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        if (!is_string($value) || $value === '') {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }
}
