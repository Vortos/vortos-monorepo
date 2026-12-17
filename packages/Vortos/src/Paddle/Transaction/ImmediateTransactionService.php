<?php

declare(strict_types=1);

namespace Vortos\Paddle\Transaction;

use Paddle\SDK\Entities\Shared\CurrencyCode;
use Paddle\SDK\Entities\Shared\CustomData;
use Paddle\SDK\Entities\Shared\Money as SdkMoney;
use Paddle\SDK\Entities\Shared\PriceQuantity;
use Paddle\SDK\Entities\Shared\TaxMode;
use Paddle\SDK\Undefined;
use Paddle\SDK\Resources\Transactions\Operations\Create\TransactionCreateItem as SdkCreateItem;
use Paddle\SDK\Resources\Transactions\Operations\Create\TransactionCreateItemWithPrice;
use Paddle\SDK\Resources\Transactions\Operations\CreateTransaction;
use Paddle\SDK\Resources\Transactions\Operations\Preview\TransactionItemPreviewWithPriceId;
use Paddle\SDK\Resources\Transactions\Operations\Price\TransactionNonCatalogPrice;
use Paddle\SDK\Resources\Transactions\Operations\PreviewTransaction;
use Paddle\SDK\Resources\Transactions\Operations\UpdateTransaction;
use Vortos\Paddle\Api\PaddleApiClientInterface;
use Vortos\Paddle\Transaction\Contract\ImmediateTransactionServiceInterface;
use Vortos\Paddle\Transaction\Operation\CreateTransactionRequest;
use Vortos\Paddle\Transaction\Operation\TransactionItemRequest;
use Vortos\Paddle\Transaction\Operation\UpdateTransactionRequest;
use Vortos\Paddle\ValueObject\PaddleTransactionId;

final class ImmediateTransactionService implements ImmediateTransactionServiceInterface
{
    public function __construct(private readonly PaddleApiClientInterface $client) {}

    public function create(CreateTransactionRequest $request): PaddleTransactionId
    {
        $items = array_map(
            fn(TransactionItemRequest $item) => $this->toSdkCreateItem($item),
            $request->items
        );

        $op = $request->customData !== null
            ? new CreateTransaction(
                items:      $items,
                customerId: $request->customerId->value,
                customData: new CustomData($request->customData),
            )
            : new CreateTransaction(
                items:      $items,
                customerId: $request->customerId->value,
            );

        $sdkTransaction = $this->client->call(
            fn() => $this->client->sdk()->transactions->create($op)
        );

        return PaddleTransactionId::of($sdkTransaction->id);
    }

    /**
     * Maps a wrapper line to the SDK's catalog or non-catalog create item.
     * Non-catalog lines carry an inline price (exact unit amount) on an existing
     * product, so callers can charge a runtime-derived amount without a catalog price.
     */
    private function toSdkCreateItem(TransactionItemRequest $item): SdkCreateItem|TransactionCreateItemWithPrice
    {
        if ($item->isNonCatalog()) {
            $description = $item->description ?? 'Registration payment';

            return new TransactionCreateItemWithPrice(
                new TransactionNonCatalogPrice(
                    description: $description,
                    unitPrice:   new SdkMoney(
                        $item->unitPrice->toAmountString(),
                        CurrencyCode::from(strtoupper($item->unitPrice->currencyCode)),
                    ),
                    productId:   $item->productId,
                    // Left Undefined, Paddle prints the product's name on every
                    // line — see TransactionItemRequest on why that is not the
                    // same field as the description.
                    name:        $item->name ?? $description,
                    // Undefined means Paddle's default bounds, which render a
                    // quantity stepper and a remove button on a server-priced
                    // line. Pinned min = max = the quantity we priced.
                    quantity:    $item->fixedQuantity
                        ? new PriceQuantity($item->quantity, $item->quantity)
                        : new Undefined(),
                    // Tax on top of the price, always, never whatever the account is set to:
                    // the price is what we asked for and what the payment events compare
                    // against (PaddlePaymentEvents takes the tax off the total and off every
                    // refund). Inherited from the account, a change in Paddle's dashboard
                    // would make every taxed payment look like the wrong amount.
                    taxMode:     TaxMode::External(),
                ),
                $item->quantity,
            );
        }

        return new SdkCreateItem($item->priceId->value, $item->quantity);
    }

    public function get(PaddleTransactionId $id): Transaction
    {
        $sdk = $this->client->call(
            fn() => $this->client->sdk()->transactions->get($id->value)
        );

        return Transaction::fromSdk($sdk);
    }

    public function update(PaddleTransactionId $id, UpdateTransactionRequest $request): void
    {
        $this->client->call(
            fn() => $this->client->sdk()->transactions->update(
                $id->value,
                new UpdateTransaction()
            )
        );
    }

    public function preview(CreateTransactionRequest $request): TransactionPreviewResult
    {
        $items = array_map(
            fn($item) => new TransactionItemPreviewWithPriceId($item->priceId->value, $item->quantity),
            $request->items
        );

        $sdkPreview = $this->client->call(
            fn() => $this->client->sdk()->transactions->preview(
                new PreviewTransaction(
                    items:      $items,
                    customerId: $request->customerId->value,
                )
            )
        );

        return new TransactionPreviewResult(
            subtotal:     $sdkPreview->details->totals->subtotal,
            tax:          $sdkPreview->details->totals->tax,
            total:        $sdkPreview->details->totals->total,
            currencyCode: (string) $sdkPreview->currencyCode,
            lineItems:    array_map(
                fn($item) => new TransactionLineItem(
                    id:       '',
                    priceId:  $item->priceId ?? '',
                    quantity: $item->quantity,
                    total:    $item->totals->total,
                    subtotal: $item->totals->subtotal,
                    tax:      $item->totals->tax,
                ),
                $sdkPreview->details->lineItems
            ),
        );
    }

    public function getInvoicePdfUrl(PaddleTransactionId $id): string
    {
        $data = $this->client->call(
            fn() => $this->client->sdk()->transactions->getInvoicePDF($id->value)
        );

        return $data->url;
    }

    public function list(): array
    {
        $collection = $this->client->call(
            fn() => $this->client->sdk()->transactions->list()
        );

        return array_map(
            fn($sdk) => Transaction::fromSdk($sdk),
            iterator_to_array($collection)
        );
    }
}
