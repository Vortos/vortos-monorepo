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

        $amount = self::money(is_array($totals) ? ($totals['total'] ?? null) : null, $currency, $event);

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

        // The customer's side of the adjustment: what left (or came back to) our account.
        $amount = self::money($event->data['totals']['total'] ?? null, self::string($event->data['currency_code'] ?? null), $event);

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
