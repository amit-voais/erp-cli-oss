<?php

namespace App\Cli\Writers;

use App\Transaction;
use App\Utils\TransactionUtil;

/**
 * Records a payment against an invoice.
 *
 * Through TransactionUtil so that the invoice's payment status follows: a
 * payment row inserted on its own leaves the invoice reading "due" for money
 * that has already arrived, and the customer keeps appearing on the
 * receivables list after they have paid.
 *
 * Overpayment is refused rather than absorbed. It is nearly always a typo, and
 * an invoice paid more than it is worth quietly breaks the ledger it feeds.
 */
class PaymentWriter
{
    private const METHODS = ['cash', 'card', 'cheque', 'bank_transfer', 'other'];

    public static function describe()
    {
        return [
            'create' => [
                'required' => ['transaction_id', 'amount'],
                'optional' => ['method', 'paid_on', 'note', 'account_id', 'card_number', 'cheque_number'],
                'notes' => 'transaction_id is an invoice from sells or purchases. '
                    .'method is cash (default), card, cheque, bank_transfer or other. '
                    .'The amount cannot exceed what is still owed — check that first with '
                    .'erp get sells <id>.',
            ],
        ];
    }

    public static function create(array $input, $business_id, $user_id)
    {
        $transactionUtil = app(TransactionUtil::class);

        $transaction = Transaction::where('business_id', $business_id)
            ->whereIn('type', ['sell', 'purchase', 'expense'])
            ->find($input['transaction_id'] ?? null);

        if (! $transaction) {
            throw new \InvalidArgumentException(
                'transaction_id does not exist in this business, or is not something payable'
            );
        }

        $amount = round((float) ($input['amount'] ?? 0), 4);

        if ($amount <= 0) {
            throw new \InvalidArgumentException('amount must be greater than zero');
        }

        $paid = (float) $transaction->payment_lines()->sum('amount');
        $due = round((float) $transaction->final_total - $paid, 4);

        if ($amount > $due) {
            throw new \InvalidArgumentException(sprintf(
                'Only %.2f is still owed on this invoice (total %.2f, already paid %.2f)',
                $due, $transaction->final_total, $paid
            ));
        }

        $method = $input['method'] ?? 'cash';

        if (! in_array($method, self::METHODS)) {
            throw new \InvalidArgumentException('method must be one of: '.implode(', ', self::METHODS));
        }

        $preview = [
            'transaction_id' => $transaction->id,
            'invoice_no' => $transaction->invoice_no ?: $transaction->ref_no,
            'invoice_total' => round((float) $transaction->final_total, 2),
            'already_paid' => round($paid, 2),
            'due_before' => round($due, 2),
            'paying' => round($amount, 2),
            'due_after' => round($due - $amount, 2),
            'method' => $method,
        ];

        if (empty($input['commit'])) {
            return array_merge($preview, ['committed' => false]);
        }

        $payment = [
            'amount' => $amount,
            'method' => $method,
            'paid_on' => $input['paid_on'] ?? \Carbon::now()->toDateTimeString(),
            'note' => $input['note'] ?? '',
            'account_id' => $input['account_id'] ?? null,
            'card_number' => $input['card_number'] ?? null,
            'cheque_number' => $input['cheque_number'] ?? null,
        ];

        /* Inserted, not handed to createOrUpdatePaymentLines.

           That method takes the complete set of payment lines for a
           transaction and makes the transaction match it — it belongs to the
           create-and-edit-invoice flow. Called here with a single payment it
           did exactly what it promises: it made this the only payment, and
           the four thousand rupees already recorded against the invoice
           disappeared. This is the path the payment screen itself uses.

           business_id is passed to the reference counter rather than left to
           default, because the default reads the session and there is none
           here. */
        $prefix_type = $transaction->type === 'purchase' ? 'purchase_payment' : 'sell_payment';
        $ref_count = $transactionUtil->setAndGetReferenceCount($prefix_type, $business_id);

        $row = \App\TransactionPayment::create([
            'transaction_id' => $transaction->id,
            'business_id' => $business_id,
            'amount' => $amount,
            'method' => $method,
            'paid_on' => $payment['paid_on'],
            'note' => $payment['note'],
            'account_id' => $payment['account_id'],
            'card_number' => $payment['card_number'],
            'cheque_number' => $payment['cheque_number'],
            'payment_for' => $transaction->contact_id,
            'payment_ref_no' => $transactionUtil->generateReferenceNumber($prefix_type, $ref_count, $business_id),
            'created_by' => $user_id,
        ]);

        $transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);

        $transaction->refresh();

        return array_merge($preview, [
            'committed' => true,
            'payment_id' => $row->id,
            'payment_ref_no' => $row->payment_ref_no,
            'payment_status' => $transaction->payment_status,
        ]);
    }
}
