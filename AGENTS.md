# The `erp` command line

A command line onto your ERP. Reads most of the system, writes where it is
safe to. Built to be driven by an agent as much as by a person.

Read this before using it. The rules at the bottom are not style preferences —
they are what keeps a mistake recoverable.

## Finding your way around

Do not guess resource names or field names. Ask:

    erp resources              what exists, and which of it is writable
    erp schema <resource>      columns, filters, and what a write expects
    erp whoami                 which user and business this token acts as

The answers come from the same registry the server enforces, so they cannot be
out of date. If `erp schema` does not mention a field, the server will reject
it.

## Reading

    erp list sells --filter payment_status=due --limit 50
    erp list contacts --search "travel" --columns id,name,mobile
    erp list payments --from 2026-04-01 --to 2026-09-30
    erp get contacts 24

Only the filters `erp schema` lists are accepted. `--limit` caps at 1000; page
with `--offset`.

Output is JSON whenever it is piped, so `erp ... | jq` and reading it
programmatically both work without `--json`.

## Writing

These take writes today: `contacts`, `products`, `sells`, `expenses`,
`payments` and `ledger`. Everything else is read-only, and `erp resources`
marks which is which.

**Nothing is written without `--commit`.** Without it the command runs every
check the real thing runs and shows you what it would have done.

    # raise an invoice — priced and shown, not written
    erp create sells --data '{
      "contact_id": 811,
      "location_id": 1,
      "items": [{"variation_id": 42, "quantity": 2, "unit_price": 5000}],
      "payment": {"amount": 4000, "method": "bank_transfer"}
    }'

    # a journal entry
    erp create ledger --data '{
      "lines": [
        {"account_id": 90, "type": "debit",  "amount": 1500.50},
        {"account_id": 91, "type": "credit", "amount": 1500.50}
      ],
      "note": "September utilities",
      "batch": "sep-2026-utilities"
    }'

    # then, having read it
    erp create ledger --data '{ ... }' --commit

A journal entry must balance to the paisa, and every account named must belong
to your business. Both are refused rather than corrected.

## Rules

**Dry run first, always.** Run without `--commit`, read what comes back, then
run again with it. This is the whole safety model. An agent that goes straight
to `--commit` has skipped the only review step there is.

**Give every batch of postings a `batch`.** It is your own label and it is
stored on every line. It is how a run that turns out to be wrong gets found and
reversed as a unit instead of hunted line by line.

**One entry at a time when it matters.** Posting fifty entries in a loop with
`--commit` is fifty chances to be wrong before anyone looks. Post one, check
`erp trial-balance`, then continue.

**Check the trial balance after posting.**

    erp trial-balance
    erp trial-balance --from 2026-04-01 --to 2026-09-30

`balanced: false` means something is wrong and should be fixed before more is
posted on top of it.

**This is a live database.** It is shared with production. There is no undo
beyond posting a reversing entry.

## What the token is

An ordinary access token belonging to one user, in one business. It can read
and write exactly what that person can. It cannot reach another business —
that is enforced server-side, not by convention.

It lives in `~/.config/erp/config.json`, readable only by its owner. It is not
recoverable if lost; issue a new one and revoke the old:

    php artisan erp:token list
    php artisan erp:token revoke --id=<id>

Issuing requires a shell on the server, on purpose.

## When something is missing

Most of the ERP is read-only through this because writing a sale, a purchase or
a payment correctly means going through the application's own code — invoice
numbering, tax, stock movement and payment status all live there. A row written
straight to the table looks right in a list and is wrong in every report.

Adding a writer for a resource is a code change, not a flag. `erp resources`
will show it once it exists.
