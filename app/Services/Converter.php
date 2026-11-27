<?php

declare(strict_types=1);

namespace BeycanPress\CryptoPayLite\Services;

// Classes
use BeycanPress\CurrencyConverter;
use BeycanPress\CryptoPayLite\Helpers;
// Types
use BeycanPress\CryptoPayLite\Types\Data\PaymentDataType;
// Exceptions
use BeycanPress\CryptoPayLite\Exceptions\ConverterException;

/**
 * Currency converter service
 * @since 2.1.0
 */
class Converter
{
    /**
     * @var array<string,array<string,float>>
     */
    public static array $customPrices = [];

    /**
     * @param PaymentDataType $data
     * @return float
     */
    public static function convert(PaymentDataType $data): float
    {
        /** @var float|null */
        $paymentAmount = null;
        $order = $data->getOrder();
        $amount = $order->getAmount();
        $orderCurrency = $order->getCurrency();
        $paymentCurrency = $order->getPaymentCurrency();
        $converter = new CurrencyConverter('CryptoCompare');

        if (
            $converter->isStableCoin($orderCurrency, $paymentCurrency->getSymbol()) ||
            $converter->isSameCurrency($orderCurrency, $paymentCurrency->getSymbol())
        ) {
            $paymentAmount = $amount;
        }

        if (is_null($paymentAmount)) {
            try {
                $paymentAmount = $converter->convert($orderCurrency, $paymentCurrency->getSymbol(), $amount);
            } catch (\Exception $e) {
                Helpers::debug($e->getMessage(), 'ERROR', $e);
                $paymentAmount = null;
            }
        }

        if (is_null($paymentAmount)) {
            throw new ConverterException(
                // @phpcs:ignore
                esc_html__('There was a problem converting currency! Make sure your currency value is available in the relevant API or you define a custom value for your currency.', 'cryptopay')
            );
        }

        // Helpers::issueQuote() adds the random last digits that make it unique.
        return Helpers::toFixed($paymentAmount, 6);
    }

    /**
     * How many millionths a quote may add to the amount, to make it unique.
     * A stablecoin quote equals the order total, so every buyer of the same
     * total competes for the same amounts: it gets up to 0.009999 (less than
     * a cent). Any other currency gets up to 0.000099 of a unit, as before.
     * @param PaymentDataType $data
     * @return int
     */
    public static function getDustRange(PaymentDataType $data): int
    {
        $order = $data->getOrder();
        $converter = new CurrencyConverter('CryptoCompare');
        return $converter->isStableCoin($order->getCurrency(), $order->getPaymentCurrency()->getSymbol()) ? 9999 : 99;
    }
}
