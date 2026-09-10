<?php

namespace App\Cli\Writers;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\Utils\ProductUtil;
use App\Utils\TransactionUtil;
use App\Variation;

/**
 * Raises a sales invoice.
 *
 * Through TransactionUtil, the same path the POS screen uses, and for the same
 * reason: the invoice number comes from the business's own scheme, the totals
 * from its own tax rules, the stock movement from its own settings, and the
 * payment status from what was actually paid. An invoice written straight into
 * the transactions table has none of those. It looks correct in the sales list
 * and is wrong in every report, in the stock, and in the customer's ledger —
 * and it is wrong quietly.
 *
 * A dry run prices the whole invoice and returns it without writing, so what
 * the customer would be charged can be read before it becomes real.
 */
class SellWriter
{
    public static function describe()
    {
        return [
            'create' => [
                'required' => ['contact_id', 'location_id', 'items'],
                'optional' => ['transaction_date', 'status', 'invoice_no', 'discount_amount',
                    'discount_type', 'shipping_charges', 'sale_note', 'staff_note',
                    'payment'],
                'notes' => 'items is a list of {variation_id, quantity, unit_price?}. '
                    .'Leave unit_price out and the product\'s own selling price is used. '
                    .'status is final (default) or draft; a draft moves no stock. '
                    .'payment is optional {amount, method, paid_on?, note?} — method is '
                    .'cash, card, cheque, bank_transfer or other. Omit it and the invoice '
                    .'is raised as due. '
                    .'Get variation_id from the variations resource, contact_id from '
                    .'contacts, location_id from locations.',
            ],
        ];
    }

    public static function create(array $input, $business_id, $user_id)
    {
        $transactionUtil = app(TransactionUtil::class);
        $productUtil = app(ProductUtil::class);

        $contact = Contact::where('business_id', $business_id)->find($input['contact_id'] ?? null);

        if (! $contact) {
            throw new \InvalidArgumentException('contact_id does not exist in this business');
        }

        $location = BusinessLocation::where('business_id', $business_id)->find($input['location_id'] ?? null);

        if (! $location) {
            throw new \InvalidArgumentException('location_id does not exist in this business');
        }

        $items = $input['items'] ?? null;

        if (! is_array($items) || empty($items)) {
            throw new \InvalidArgumentException('items must hold at least one line');
        }

        $status = $input['status'] ?? 'final';

        if (! in_array($status, ['final', 'draft'])) {
            throw new \InvalidArgumentException('status must be final or draft');
        }

        $products = self::lines($items, $business_id, $productUtil);

        /* Priced by the application, not by the caller. A caller who adds the
           lines up themselves and sends a total can send one that does not
           match the lines, and the invoice would carry both. */
        $invoice_total = $productUtil->calculateInvoiceTotal($products, null, null, false);

        $discount = round((float) ($input['discount_amount'] ?? 0), 4);
        $shipping = round((float) ($input['shipping_charges'] ?? 0), 4);
        $final = round($invoice_total['final_total'] - $discount + $shipping, 4);

        if ($final < 0) {
            throw new \InvalidArgumentException('The discount is larger than the invoice');
        }

        $payment = self::payment($input['payment'] ?? null, $final);

        $preview = [
            'contact' => $contact->name ?: $contact->supplier_business_name,
            'location' => $location->name,
            'status' => $status,
            'lines' => array_map(fn ($p) => [
                'variation_id' => $p['variation_id'],
                'name' => $p['_name'],
                'quantity' => $p['quantity'],
                'unit_price' => $p['unit_price'],
                'line_total' => round($p['quantity'] * $p['unit_price'], 2),
            ], $products),
            'subtotal' => round($invoice_total['total_before_tax'], 2),
            'discount' => $discount,
            'shipping' => $shipping,
            'final_total' => round($final, 2),
            'paying_now' => $payment ? round($payment['amount'], 2) : 0,
        ];

        if (empty($input['commit'])) {
            return array_merge($preview, ['committed' => false]);
        }

        $business = Business::findOrFail($business_id);

        // Strip the helper key before anything downstream sees the lines.
        foreach ($products as &$p) {
            unset($p['_name']);
        }
        unset($p);

        $sell = [
            'business_id' => $business_id,
            'location_id' => $location->id,
            'contact_id' => $contact->id,
            'customer_group_id' => $contact->customer_group_id,
            'type' => 'sell',
            'status' => $status,
            'transaction_date' => $input['transaction_date'] ?? \Carbon::now(),
            'invoice_no' => $input['invoice_no'] ?? null,
            'final_total' => $final,
            'tax_rate_id' => null,
            'discount_type' => $input['discount_type'] ?? 'fixed',
            'discount_amount' => $discount,
            'shipping_charges' => $shipping,
            'products' => $products,
            'sale_note' => $input['sale_note'] ?? null,
            'staff_note' => $input['staff_note'] ?? null,
            'commission_agent' => null,
            'is_created_from_api' => 1,
        ];

        /* uf_data false throughout: these numbers arrived as JSON, not as text
           a person typed into a form, so they must not go through the locale
           parser that reads "1,200.50" as a number. */
        $transaction = $transactionUtil->createSellTransaction(
            $business_id, $sell, $invoice_total, $user_id, false
        );

        $transactionUtil->createOrUpdateSellLines(
            $transaction, $products, $location->id, false, null, [], false
        );

        /* A draft has not happened yet, so it moves nothing and owes nothing.
           Taking stock out for one would leave the shelf short of goods that
           were never sold. */
        if ($status === 'final') {
            foreach ($products as $product) {
                if (! empty($product['enable_stock'])) {
                    $productUtil->decreaseProductQuantity(
                        $product['product_id'], $product['variation_id'],
                        $location->id, $product['quantity']
                    );
                }
            }

            $transactionUtil->mapPurchaseSell([
                'id' => $business_id,
                'accounting_method' => $business->accounting_method,
                'location_id' => $location->id,
            ], $transaction->sell_lines, 'purchase');

            if ($payment) {
                $transactionUtil->createOrUpdatePaymentLines(
                    $transaction, [$payment], $business_id, $user_id, false
                );
            }

            $transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
        }

        $transaction->refresh();

        return [
            'committed' => true,
            'transaction_id' => $transaction->id,
            'invoice_no' => $transaction->invoice_no,
            'final_total' => (float) $transaction->final_total,
            'payment_status' => $transaction->payment_status,
            'status' => $transaction->status,
        ];
    }

    /** Turns the requested items into priced sell lines. */
    private static function lines(array $items, $business_id, ProductUtil $productUtil)
    {
        $products = [];

        foreach ($items as $i => $item) {
            $variation = Variation::with('product')->find($item['variation_id'] ?? null);

            if (! $variation || ! $variation->product || $variation->product->business_id != $business_id) {
                throw new \InvalidArgumentException(
                    'Line '.($i + 1).': variation_id '.($item['variation_id'] ?? 'missing')
                    .' does not exist in this business. Run: erp list variations'
                );
            }

            $quantity = (float) ($item['quantity'] ?? 0);

            if ($quantity <= 0) {
                throw new \InvalidArgumentException('Line '.($i + 1).': quantity must be greater than zero');
            }

            $price = isset($item['unit_price'])
                ? (float) $item['unit_price']
                : (float) $variation->sell_price_inc_tax;

            if ($price < 0) {
                throw new \InvalidArgumentException('Line '.($i + 1).': unit_price cannot be negative');
            }

            $products[] = [
                'product_id' => $variation->product_id,
                'variation_id' => $variation->id,
                'product_type' => $variation->product->type,
                'enable_stock' => $variation->product->enable_stock,
                'unit_id' => $variation->product->unit_id,
                'product_unit_id' => $variation->product->unit_id,
                'quantity' => $quantity,
                'unit_price' => $price,
                'unit_price_inc_tax' => $price,
                'unit_price_before_discount' => $price,
                'line_discount_type' => 'fixed',
                'line_discount_amount' => 0,
                'item_tax' => 0,
                'tax_id' => null,
                'sell_line_note' => $item['note'] ?? '',
                '_name' => $variation->product->name,
            ];
        }

        return $products;
    }

    private static function payment($payment, $final)
    {
        if (empty($payment)) {
            return null;
        }

        $amount = round((float) ($payment['amount'] ?? 0), 4);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('A payment must be greater than zero, or left out entirely');
        }

        if ($amount > $final) {
            throw new \InvalidArgumentException(sprintf(
                'The payment (%.2f) is more than the invoice (%.2f)', $amount, $final
            ));
        }

        $method = $payment['method'] ?? 'cash';

        if (! in_array($method, ['cash', 'card', 'cheque', 'bank_transfer', 'other'])) {
            throw new \InvalidArgumentException(
                'method must be cash, card, cheque, bank_transfer or other'
            );
        }

        return [
            'amount' => $amount,
            'method' => $method,
            'paid_on' => $payment['paid_on'] ?? \Carbon::now()->toDateTimeString(),
            'note' => $payment['note'] ?? '',
        ];
    }
}
