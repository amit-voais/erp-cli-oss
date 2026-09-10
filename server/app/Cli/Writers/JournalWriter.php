<?php

namespace App\Cli\Writers;

use Illuminate\Support\Facades\DB;
use Modules\Accounting\Entities\AccountingAccount;
use Modules\Accounting\Entities\AccountingAccountsTransaction;

/**
 * Posts a journal entry into the ledger.
 *
 * This is the one the whole exercise exists for: the ledger has a chart of
 * accounts and no entries, and nothing in the application posts to it.
 *
 * Two rules are enforced here and cannot be turned off from outside:
 *
 *   - The entry must balance. Debits and credits are compared to the paisa,
 *     because a ledger that accepts an unbalanced entry stops being a ledger
 *     and every report built on it becomes fiction.
 *   - Every account named must belong to the posting business. Otherwise a
 *     token for one business could write into another's books.
 *
 * Each posting carries a batch reference, so a run that turns out to be wrong
 * can be found and reversed as a unit rather than hunted line by line.
 */
class JournalWriter
{
    public static function describe()
    {
        return [
            'create' => [
                'required' => ['lines'],
                'optional' => ['date', 'note', 'batch', 'transaction_id'],
                'notes' => 'lines is a list of {account_id, type: debit|credit, amount, note}. '
                    .'Debits must equal credits. date defaults to today. '
                    .'batch is your own reference for the run, so it can be reversed as a unit.',
            ],
        ];
    }

    public static function create(array $input, $business_id, $user_id)
    {
        $lines = $input['lines'] ?? null;

        if (! is_array($lines) || count($lines) < 2) {
            throw new \InvalidArgumentException('lines must hold at least two entries');
        }

        $debit = 0.0;
        $credit = 0.0;
        $clean = [];

        // Accounts are gathered first so one query settles ownership for all.
        $ids = array_values(array_unique(array_map(fn ($l) => (int) ($l['account_id'] ?? 0), $lines)));

        $owned = AccountingAccount::where('business_id', $business_id)
            ->whereIn('id', $ids)
            ->pluck('name', 'id');

        foreach ($lines as $i => $line) {
            $accountId = (int) ($line['account_id'] ?? 0);
            $type = strtolower(trim((string) ($line['type'] ?? '')));
            $amount = round((float) ($line['amount'] ?? 0), 4);

            if (! isset($owned[$accountId])) {
                throw new \InvalidArgumentException(
                    'Line '.($i + 1).': account '.$accountId.' does not belong to this business'
                );
            }

            if (! in_array($type, ['debit', 'credit'])) {
                throw new \InvalidArgumentException('Line '.($i + 1).': type must be debit or credit');
            }

            if ($amount <= 0) {
                throw new \InvalidArgumentException('Line '.($i + 1).': amount must be greater than zero');
            }

            $type === 'debit' ? $debit += $amount : $credit += $amount;

            $clean[] = [
                'accounting_account_id' => $accountId,
                'account_name' => $owned[$accountId],
                'type' => $type,
                'amount' => $amount,
                'note' => $line['note'] ?? null,
            ];
        }

        /* Compared in paisa. Comparing floats directly rejects entries that
           balance perfectly but differ in the fifteenth decimal place. */
        if (round($debit * 100) !== round($credit * 100)) {
            throw new \InvalidArgumentException(sprintf(
                'Entry does not balance: debits %.2f, credits %.2f, difference %.2f',
                $debit, $credit, $debit - $credit
            ));
        }

        $date = ! empty($input['date']) ? $input['date'] : now()->toDateString();
        $batch = trim((string) ($input['batch'] ?? '')) ?: 'cli-'.now()->format('YmdHis');

        $preview = [
            'batch' => $batch,
            'date' => $date,
            'debit_total' => round($debit, 2),
            'credit_total' => round($credit, 2),
            'lines' => $clean,
        ];

        // Dry run: everything above has been checked, nothing has been written.
        if (empty($input['commit'])) {
            return array_merge($preview, ['committed' => false]);
        }

        $written = DB::transaction(function () use ($clean, $date, $batch, $input, $user_id) {
            $ids = [];

            foreach ($clean as $line) {
                $row = AccountingAccountsTransaction::create([
                    'accounting_account_id' => $line['accounting_account_id'],
                    'type' => $line['type'],
                    'sub_type' => 'journal_entry',
                    'amount' => $line['amount'],
                    'operation_date' => $date,
                    'transaction_id' => $input['transaction_id'] ?? null,
                    'note' => trim(($input['note'] ?? '').' ['.$batch.']'),
                    'created_by' => $user_id,
                ]);

                $ids[] = $row->id;
            }

            return $ids;
        });

        return array_merge($preview, ['committed' => true, 'ledger_ids' => $written]);
    }
}
