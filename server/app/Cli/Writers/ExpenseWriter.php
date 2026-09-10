<?php

namespace App\Cli\Writers;

use App\BusinessLocation;
use App\Transaction;
use App\Utils\TransactionUtil;

/**
 * Records an expense.
 *
 * Simpler than a sale — no lines, no stock — but still a transaction, so it
 * gets its reference number from the business's own scheme and its payment
 * status from what was actually paid rather than from what the caller
 * asserted.
 */
class ExpenseWriter
{
    public static function describe()
    {
        return [
            'create' => [
                'required' => ['location_id', 'final_total'],
                'optional' => ['expense_category_id', 'transaction_date', 'ref_no', 'contact_id',
                    'expense_for', 'additional_notes', 'is_refund', 'payment'],
                'notes' => 'expense_category_id comes from the expense_categories resource, '
                    .'expense_for is a user id when the expense belongs to someone. '
                    .'payment is optional {amount, method, paid_on?} — leave it out and the '
                    .'expense is recorded as unpaid.',
            ],
        ];
    }

    public static function create(array $input, $business_id, $user_id)
    {
        $transactionUtil = app(TransactionUtil::class);

        $location = BusinessLocation::where('business_id', $business_id)->find($input['location_id'] ?? null);

        if (! $location) {
            throw new \InvalidArgumentException('location_id does not exist in this business');
        }

        $total = round((float) ($input['final_total'] ?? 0), 4);

        if ($total <= 0) {
            throw new \InvalidArgumentException('final_total must be greater than zero');
        }

        if (! empty($input['expense_category_id'])) {
            $exists = \DB::table('expense_categories')
                ->where('id', $input['expense_category_id'])
                ->where('business_id', $business_id)
                ->exists();

            if (! $exists) {
                throw new \InvalidArgumentException(
                    'expense_category_id does not exist in this business. Run: erp list expense_categories'
                );
            }
        }

        $paying = round((float) ($input['payment']['amount'] ?? 0), 4);

        if ($paying > $total) {
            throw new \InvalidArgumentException('The payment is more than the expense');
        }

        $preview = [
            'location' => $location->name,
            'final_total' => round($total, 2),
            'paying_now' => round($paying, 2),
            'category_id' => $input['expense_category_id'] ?? null,
            'date' => $input['transaction_date'] ?? now()->toDateString(),
        ];

        if (empty($input['commit'])) {
            return array_merge($preview, ['committed' => false]);
        }

        $ref = $input['ref_no'] ?? null;

        if (empty($ref)) {
            $count = $transactionUtil->setAndGetReferenceCount('expense', $business_id);
            $ref = $transactionUtil->generateReferenceNumber('expense', $count, $business_id);
        }

        $transaction = Transaction::create([
            'business_id' => $business_id,
            'location_id' => $location->id,
            'type' => 'expense',
            'status' => 'final',
            'payment_status' => 'due',
            'ref_no' => $ref,
            'transaction_date' => $input['transaction_date'] ?? now()->toDateTimeString(),
            'total_before_tax' => $total,
            'final_total' => $total,
            'expense_category_id' => $input['expense_category_id'] ?? null,
            'expense_for' => $input['expense_for'] ?? null,
            'contact_id' => $input['contact_id'] ?? null,
            'additional_notes' => $input['additional_notes'] ?? null,
            'is_refund' => (int) ($input['is_refund'] ?? 0),
            'created_by' => $user_id,
        ]);

        if ($paying > 0) {
            $transactionUtil->createOrUpdatePaymentLines($transaction, [[
                'amount' => $paying,
                'method' => $input['payment']['method'] ?? 'cash',
                'paid_on' => $input['payment']['paid_on'] ?? now()->toDateTimeString(),
                'note' => $input['payment']['note'] ?? '',
            ]], $business_id, $user_id, false);
        }

        $transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
        $transaction->refresh();

        return [
            'committed' => true,
            'transaction_id' => $transaction->id,
            'ref_no' => $transaction->ref_no,
            'final_total' => (float) $transaction->final_total,
            'payment_status' => $transaction->payment_status,
        ];
    }
}
