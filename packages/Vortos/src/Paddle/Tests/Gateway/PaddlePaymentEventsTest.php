<?php

declare(strict_types=1);

namespace Vortos\Paddle\Tests\Gateway;

use PHPUnit\Framework\TestCase;
use Vortos\Paddle\Gateway\PaddlePaymentEvents;
use Vortos\Paddle\Webhook\Event\UnknownPaddleWebhookEvent;
use Vortos\Payments\Event\PaymentEventKind;
use Vortos\Payments\Exception\UnreadableNotificationException;

final class PaddlePaymentEventsTest extends TestCase
{
    public function testACompletedTransactionIsASettlementOfOurReference(): void
    {
        $event = PaddlePaymentEvents::from($this->event('transaction.completed', $this->transaction()));

        self::assertNotNull($event);
        self::assertSame(PaymentEventKind::Settled, $event->kind);
        self::assertSame('paddle', $event->gateway);
        self::assertSame('pay-1', $event->reference);
        self::assertSame('txn_01', $event->gatewayTransactionId);
        self::assertSame(5_000, $event->amount->minorUnits);
        self::assertSame('USD', $event->amount->currency->code);
    }

    public function testTaxPaddleAddsOnTopIsNotPartOfWhatWeAskedFor(): void
    {
        // A buyer in a VAT country: price 5000, Paddle adds 1000 tax and remits it itself.
        $data = $this->transaction();
        $data['details']['totals'] = ['total' => '6000', 'tax' => '1000', 'currency_code' => 'USD'];
        $data['items'] = [['price' => ['tax_mode' => 'external']]];

        self::assertSame(5_000, PaddlePaymentEvents::from($this->event('transaction.completed', $data))?->amount->minorUnits);
    }

    public function testTaxInsideThePriceLeavesThePriceAsCharged(): void
    {
        $data = $this->transaction();
        $data['details']['totals'] = ['total' => '5000', 'tax' => '833', 'currency_code' => 'USD'];
        $data['items'] = [['price' => ['tax_mode' => 'internal']]];

        self::assertSame(5_000, PaddlePaymentEvents::from($this->event('transaction.completed', $data))?->amount->minorUnits);
    }

    public function testARefundGivesBackThePriceWithoutTheTaxPaddleRefunds(): void
    {
        $data = $this->adjustment('refund', 'approved');
        $data['totals'] = ['total' => '1800', 'tax' => '300'];

        self::assertSame(1_500, PaddlePaymentEvents::from($this->event('adjustment.updated', $data))?->amount->minorUnits);
    }

    public function testSubscriptionBillingIsLeftToTheBillingHandlers(): void
    {
        $renewal = $this->transaction();
        unset($renewal['custom_data']);
        $renewal['subscription_id'] = 'sub_01';
        $refund = $this->adjustment('refund', 'approved') + ['subscription_id' => 'sub_01'];

        self::assertNull(PaddlePaymentEvents::from($this->event('transaction.completed', $renewal)));
        self::assertNull(PaddlePaymentEvents::from($this->event('adjustment.updated', $refund)));
    }

    public function testAFailedPaymentIsADeclineNotAnEnd(): void
    {
        // Paddle keeps the checkout open after a declined card; the payer may try again.
        $event = PaddlePaymentEvents::from($this->event('transaction.payment_failed', $this->transaction()));

        self::assertSame(PaymentEventKind::Declined, $event?->kind);
    }

    public function testATransactionPaddleMadeItselfHasNoReference(): void
    {
        $data = $this->transaction();
        unset($data['custom_data']);

        $event = PaddlePaymentEvents::from($this->event('transaction.completed', $data));

        self::assertNull($event?->reference);
        self::assertSame('txn_01', $event?->gatewayTransactionId);
    }

    public function testAnApprovedRefundIsMoneyGoingBack(): void
    {
        $event = PaddlePaymentEvents::from($this->event('adjustment.updated', $this->adjustment('refund', 'approved')));

        self::assertSame(PaymentEventKind::Refunded, $event?->kind);
        self::assertSame('adj_01', $event?->gatewayRefundId);
        self::assertSame('txn_01', $event?->gatewayTransactionId);
        self::assertSame(1_500, $event?->amount->minorUnits);
        self::assertSame('2026-12-01T10:00:00+00:00', $event?->occurredAt->format(\DATE_ATOM));
        self::assertTrue($event?->kind->returnsMoney());
    }

    public function testARejectedRefundMovedNothing(): void
    {
        $event = PaddlePaymentEvents::from($this->event('adjustment.updated', $this->adjustment('refund', 'rejected')));

        self::assertSame(PaymentEventKind::RefundDeclined, $event?->kind);
    }

    public function testARefundStillAwaitingApprovalIsNothingYet(): void
    {
        self::assertNull(PaddlePaymentEvents::from($this->event('adjustment.created', $this->adjustment('refund', 'pending_approval'))));
    }

    public function testAChargebackIsMoneyGoingBack(): void
    {
        // These used to be dropped: the action was not even a known value.
        $event = PaddlePaymentEvents::from($this->event('adjustment.created', $this->adjustment('chargeback', 'approved')));

        self::assertSame(PaymentEventKind::ChargedBack, $event?->kind);
        self::assertTrue($event?->kind->returnsMoney());
    }

    public function testAWonDisputeIsMoneyComingBack(): void
    {
        $event = PaddlePaymentEvents::from($this->event('adjustment.created', $this->adjustment('chargeback_reverse', 'approved')));

        self::assertSame(PaymentEventKind::ChargebackReversed, $event?->kind);
    }

    public function testWarningsAndCreditsAreNotMoneyMoving(): void
    {
        self::assertNull(PaddlePaymentEvents::from($this->event('adjustment.created', $this->adjustment('chargeback_warning', 'approved'))));
        self::assertNull(PaddlePaymentEvents::from($this->event('adjustment.created', $this->adjustment('credit', 'approved'))));
        self::assertNull(PaddlePaymentEvents::from($this->event('subscription.updated', ['id' => 'sub_01'])));
    }

    public function testAnUnreadableAmountIsRefusedLoudlyNotSkipped(): void
    {
        $data = $this->transaction();
        $data['details']['totals']['total'] = '12.50';

        $this->expectException(UnreadableNotificationException::class);

        PaddlePaymentEvents::from($this->event('transaction.completed', $data));
    }

    /** @param array<string, mixed> $data */
    private function event(string $type, array $data): UnknownPaddleWebhookEvent
    {
        return new UnknownPaddleWebhookEvent('evt_01', 'ntf_01', $type, new \DateTimeImmutable('2026-12-02T00:00:00Z'), $data);
    }

    /** @return array<string, mixed> */
    private function transaction(): array
    {
        return [
            'id'          => 'txn_01',
            'custom_data' => ['reference' => 'pay-1'],
            'details'     => ['totals' => ['total' => '5000', 'currency_code' => 'USD']],
        ];
    }

    /** @return array<string, mixed> */
    private function adjustment(string $action, string $status): array
    {
        return [
            'id'             => 'adj_01',
            'action'         => $action,
            'status'         => $status,
            'transaction_id' => 'txn_01',
            'currency_code'  => 'USD',
            'totals'         => ['total' => '1500'],
            'created_at'     => '2026-12-01T10:00:00Z',
            'reason'         => 'requested by customer',
        ];
    }
}
