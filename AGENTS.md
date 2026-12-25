# The `erp` command line

A command line onto CorpRaasta. Reads most of the system, writes where it is
safe to. Built to be driven by an agent as much as by a person.

Read this before using it. The rules at the bottom are not style preferences —
they are what keeps a mistake recoverable.

## Finding your way around

Do not guess resource names or field names. Ask:

    erp resources              what you can reach, and what you can do to each
    erp schema <resource>      columns, filters, and what each action expects
    erp actions [resource]     everything you may do
    erp reports                the reports you may run
    erp whoami                 which ERP, user and business this is
    erp profiles               the ERPs signed in to on this machine

The answers come from the same declarations the server enforces, so they cannot
be out of date, and they hold only what this token's user may use. If `erp schema` does not mention a field, the server will reject
it.

More than one ERP may be stored. Say which with `--profile <name>` on every command,
and do not change the one in use (`erp use`) for somebody else. Installing and
signing in: `docs/USING.md`.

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

`erp actions` says what can be done and what each action wants. Run one with
`erp do <resource> <action>`; `erp create`, `erp update` and `erp delete` are
the same thing, shorter.

    erp do brands update --id 12 --data '{"name": "Loom & Co"}'
    erp delete stock_adjustments --id 913 --commit
    erp create contacts --data - < contact.json

**Nothing is written without `--commit`.** Without it the command runs every
check the real thing runs and shows you what it would have done.

    # raise an invoice — priced and shown, not written
    erp create sells --data '{
      "contact_id": 811,
      "location_id": 17,
      "items": [{"variation_id": 1372, "quantity": 2, "unit_price": 5000}],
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

Many at once, one per row of a file:

    erp bulk contacts create --file parties.csv             checks every row
    erp bulk contacts create --file parties.csv --commit    writes them

It stops at the first row that fails (`--continue` goes on) and writes what
became of each row next to the file. Run the same command again and only the
rows not yet done are sent. `repeated` means an earlier run, perhaps of another
file, had already done a row just like it: it was not done again. If it is a new
one that only looks alike, run with `--key <a name>`. `unsure` means the answer was
lost; run the same command again. For nested fields name the column `payment.amount`
or `items.0.variation_id`.

Selling follows the person's own screens. Someone with only the POS needs an open
cash register and may not choose a date; the customer's credit limit, the most
discount they may give, and stock all hold, in a preview as well. Whether tax is
on each line or on the whole invoice is the business's own setting: `unit_price`
is with tax in the first case and before it in the second, and the preview shows
the `tax`. No message is sent to the customer.

## Reports

    erp report profit_loss --param from=2026-04-01 --param to=2026-09-30
    erp report stock_report --csv stock.csv
    erp gst sales --from 2026-09-01 --to 2026-09-30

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

**If an answer is lost, do not simply send it again.** Repeat it with the
`--key` the error names. The same key is never done twice; without one you may
raise the same invoice twice. Give your own `--key` in anything scripted.

**Read what a deletion says before committing it.** Its preview names the record,
what goes with it, and whether it can be undone.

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

It lives in `~/.config/erp/config.json`, readable only by its owner, and goes only to
the address it was entered for. It is not recoverable if lost; issue a new one and
revoke the old, on the server, in the ERP's folder:

    php artisan erp:token list
    php artisan erp:token revoke --id=<id>

Issuing requires a shell on the server, on purpose.

## When something is missing

A 403 says which permission or plan is missing; that is for the ERP's owner to
change, not for you to work around. `docs/cli/COVERAGE.md` lists what is left
out on purpose, and why.

Anything else is a code change, not a flag: `docs/cli/ADDING-AN-AREA.md`. A row
written straight to a table looks right in a list and is wrong in every report.
